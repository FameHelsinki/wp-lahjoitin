<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Composer\InstalledVersions;
use Throwable;

/**
 * Schedules and runs listener jobs and handles retries, recovery and failure notices.
 */
final class Runner
{
    public const GROUP = 'fame-lahjoitukset-webhooks';
    public const RUN = 'fame_lahjoitukset_webhooks_run_listener';
    public const REPAIR = 'fame_lahjoitukset_webhooks_repair';
    public const CLEANUP = 'fame_lahjoitukset_webhooks_cleanup';
    public const RECORD = 'fame_lahjoitukset_webhooks_record_result';
    public const OBSERVER = '_received';
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 43200];

    /** Pauses in milliseconds between result writes inside the worker, about 18 s in all. */
    private const RECORD_PAUSES_MS = [0, 100, 500, 2000, 5000, 10000];

    /**
     * Seconds before each deferred result write. The last one runs well within
     * Store::REVIEW_HOLD_SECONDS after the lease of the attempt has expired.
     */
    private const RECORD_DEFERRALS = [60, 300, 900];

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @param (\Closure(int): void)|null $sleep Pause in milliseconds; tests replace it. */
    public function __construct(
        private Config $config,
        private Registry $registry,
        private Store $store,
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    public static function loadScheduler(): void
    {
        $directory = dirname(__DIR__, 2) . '/vendor/woocommerce/action-scheduler';
        if (!is_file($directory . '/action-scheduler.php')
            && class_exists(InstalledVersions::class)
            && InstalledVersions::isInstalled('woocommerce/action-scheduler')
        ) {
            $directory = InstalledVersions::getInstallPath('woocommerce/action-scheduler') ?? $directory;
        }
        if (is_file($directory . '/action-scheduler.php')) {
            require_once $directory . '/action-scheduler.php';
        }
    }

    public static function schedulerReady(): bool
    {
        return class_exists(\ActionScheduler::class) && \ActionScheduler::is_initialized();
    }

    public function ensureScheduled(): void
    {
        if (!self::schedulerReady()) {
            return;
        }
        $intervals = [self::CLEANUP => Store::CLEANUP_INTERVAL_SECONDS];
        if ($this->config->enabled()) {
            $intervals[self::REPAIR] = MINUTE_IN_SECONDS;
        }
        try {
            foreach ($intervals as $hook => $interval) {
                if (!as_has_scheduled_action($hook, [], self::GROUP)) {
                    as_schedule_recurring_action(time() + $interval, $interval, $hook, [], self::GROUP, true);
                }
            }
        } catch (Throwable) {
            self::log('schedule_failed');
        }
    }

    public function dispatch(?int $rowId = null): void
    {
        if (!$this->config->enabled() || !self::schedulerReady()) {
            return;
        }
        try {
            foreach ($this->store->dueJobs($rowId) as $job) {
                $args = [$job['event_row_id'], $job['listener']];
                if (!as_has_scheduled_action(self::RUN, $args, self::GROUP)) {
                    // SQL claims the job atomically; Scheduler only wakes the worker.
                    as_enqueue_async_action(self::RUN, $args, self::GROUP);
                }
            }
        } catch (Throwable) {
            self::log('schedule_failed');
        }
    }

    /**
     * Return a fixed error code for the Scheduler log, never a listener message.
     */
    public function run(int $rowId, string $listener): ?string
    {
        if (!$this->config->enabled()) {
            return null;
        }
        $job = $this->store->claimJob($rowId, $listener);
        if ($job === null) {
            return null;
        }
        $event = $this->store->loadEvent($rowId);
        if (is_wp_error($event)) {
            return $this->finish($rowId, $listener, $job, 'claimed', 'payload_read_failed', true);
        }
        if ($event === null) {
            return $this->finish($rowId, $listener, $job, 'claimed', 'payload_unavailable');
        }

        $callback = $this->registry->listenersFor($event->type())[$listener] ?? null;
        if ($listener !== self::OBSERVER && $callback === null) {
            return $this->finish($rowId, $listener, $job, 'claimed', 'listener_missing', true);
        }
        if (!$this->store->startJob($rowId, $listener, $job['token'])) {
            return 'listener_start_failed';
        }

        if ($listener === self::OBSERVER) {
            $this->notify('fame_lahjoitukset_webhooks/received', $event);
            $this->notify('fame_lahjoitukset_webhooks/received/' . $event->type(), $event);
            return $this->finish($rowId, $listener, $job, 'running');
        }

        try {
            $result = $callback($event);
        } catch (PermanentFailure) {
            return $this->finish($rowId, $listener, $job, 'running', 'permanent_failure');
        } catch (Throwable) {
            return $this->finish($rowId, $listener, $job, 'running', 'listener_error', true);
        }

        return is_wp_error($result)
            ? $this->finish($rowId, $listener, $job, 'running', 'listener_error', true)
            : $this->finish($rowId, $listener, $job, 'running');
    }

    public function repair(): void
    {
        if (!$this->config->enabled() || !$this->store->install()) {
            return;
        }
        $this->deliverFailureNotices();
        foreach ($this->store->expiredJobs() as $job) {
            $rowId = $job['event_row_id'];
            $listener = $job['listener'];
            if ($job['status'] === 'claimed') {
                $this->finish($rowId, $listener, $job, 'claimed', 'claim_timed_out', true);
                continue;
            }

            // The listener may have committed a side effect before it stopped.
            // Hold manual retries while the attempt may still run or record its result.
            $code = 'listener_outcome_unknown';
            if ($this->store->finishJob(
                $rowId,
                $listener,
                $job['token'],
                'needs_review',
                $code,
                Store::REVIEW_HOLD_SECONDS,
            )) {
                self::log($code);
                $this->notify('fame_lahjoitukset_webhooks/failed', $job['event_id'], $job['type'], $listener, $code);
            }
        }
        $this->dispatch();
    }

    public function cleanup(): void
    {
        if (!$this->store->hasStorage()) {
            return;
        }
        if (!$this->store->install()) {
            self::log('payload_expiry_failed');
            return;
        }
        if (!$this->store->cleanup()) {
            self::log('payload_expiry_failed');
        }
        if (!$this->store->pruneLog($this->config->logDays())) {
            self::log('log_cleanup_failed');
        }
    }

    public function retry(string $eventId, ?string $expectedStatus = null): bool
    {
        if (!$this->config->enabled() || !$this->store->install()) {
            return false;
        }
        $waitingType = $expectedStatus === null || $expectedStatus === 'waiting_listener'
            ? $this->store->waitingType($eventId)
            : null;
        if ($waitingType !== null) {
            $rowId = $this->store->queueWaiting($eventId, $this->registry->jobNamesFor($waitingType));
        } elseif ($expectedStatus === 'waiting_listener') {
            return false;
        } else {
            $rowId = $this->store->retryFailed($eventId, $expectedStatus ?? 'failed', $this->canRetryReviewedJob(...));
        }
        if ($rowId === null) {
            return false;
        }
        $this->dispatch($rowId);
        return true;
    }

    private function canRetryReviewedJob(int $rowId, string $listener, string $token): bool
    {
        if (!self::schedulerReady()) {
            return false;
        }

        global $wpdb;
        try {
            // The token limits the search to this attempt, including actions
            // already claimed by a Scheduler worker.
            /** @var array<int, \ActionScheduler_Action> $actions */
            $actions = DatabaseConnection::withPrimaryReads($wpdb, static fn (): array => as_get_scheduled_actions([
                'hook' => self::RECORD,
                'group' => self::GROUP,
                'status' => [\ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING],
                'search' => $token,
                'per_page' => -1,
            ]));
            if ($wpdb->last_error !== '') {
                return false;
            }
            foreach ($actions as $action) {
                $args = $action->get_args();
                if (($args[0] ?? null) === $rowId && ($args[1] ?? null) === $listener && ($args[2] ?? null) === $token) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    /**
     * Write a result that a deferred attempt could not save. Only the result is
     * written again: the listener itself never runs from here.
     */
    public function recordResult(
        int $rowId,
        string $listener,
        string $token,
        string $status,
        string $code,
        int $delay,
        int $deferral,
    ): void {
        if (!in_array($status, ['done', 'pending', 'failed'], true)) {
            return;
        }
        $code = $code === '' ? null : $code;
        $written = $this->store->install()
            && $this->store->finishJob($rowId, $listener, $token, $status, $code, $delay, 'running');
        if ($written) {
            $this->afterRecorded($token, $status, $code);
            return;
        }
        if ($this->store->ownsJob($rowId, $listener, $token) === false) {
            // A manual retry or another write has taken over this job.
            self::log('result_superseded');
            return;
        }
        if (!$this->deferResult($rowId, $listener, $token, $status, $code, $delay, $deferral + 1)) {
            self::log('finish_failed');
        }
    }

    /** @param array{attempts:int,token:string} $job */
    private function finish(
        int $rowId,
        string $listener,
        array $job,
        string $from,
        ?string $code = null,
        bool $retry = false,
    ): ?string {
        $delay = $retry ? ($this->retryDelays($listener)[$job['attempts'] - 1] ?? null) : null;
        $status = $code === null ? 'done' : ($delay !== null ? 'pending' : 'failed');

        $outcome = $this->persistResult($rowId, $listener, $job['token'], $from, $status, $code, $delay ?? 0);
        if ($outcome !== 'recorded') {
            return $outcome;
        }
        $this->afterRecorded($job['token'], $status, $code);
        return $code;
    }

    private function afterRecorded(string $token, string $status, ?string $code): void
    {
        if ($status !== 'failed') {
            return;
        }
        self::log((string) $code);
        $this->deliverFailureNotices($token);
    }

    private function deliverFailureNotices(?string $token = null): void
    {
        if (!$this->config->enabled()) {
            return;
        }
        foreach ($this->store->pendingFailureNotices($token) as $notice) {
            if ($this->store->takeFailureNotice($notice['id'])) {
                $this->notify('fame_lahjoitukset_webhooks/failed', $notice['event_id'], $notice['type'], $notice['listener'], $notice['error_code']);
            }
        }
    }

    /**
     * Save a result. For a started listener the outcome is known only to this
     * worker, so keep retrying the write and then hand it to a deferred action.
     *
     * @return string 'recorded', or the fixed code for this attempt
     */
    private function persistResult(
        int $rowId,
        string $listener,
        string $token,
        string $from,
        string $status,
        ?string $code,
        int $delay = 0,
    ): string {
        // A claimed job has not entered the listener. Repair retries it safely.
        $pauses = $from === 'running' ? self::RECORD_PAUSES_MS : [0, 50, 100];
        foreach ($pauses as $pause) {
            if ($pause > 0) {
                ($this->sleep)($pause);
            }
            if ($this->store->finishJob($rowId, $listener, $token, $status, $code, $delay, $from)) {
                return 'recorded';
            }
            if ($from === 'running' && $this->store->ownsJob($rowId, $listener, $token) === false) {
                self::log('result_superseded');
                return 'result_superseded';
            }
        }

        if ($from === 'running' && $this->deferResult($rowId, $listener, $token, $status, $code, $delay, 0)) {
            self::log('finish_deferred');
            return 'finish_deferred';
        }
        self::log('finish_failed');
        return 'finish_failed';
    }

    private function deferResult(
        int $rowId,
        string $listener,
        string $token,
        string $status,
        ?string $code,
        int $delay,
        int $deferral,
    ): bool {
        $wait = self::RECORD_DEFERRALS[$deferral] ?? null;
        if ($wait === null || !self::schedulerReady()) {
            return false;
        }
        try {
            // The args carry only IDs, a token and fixed codes: no event data.
            return $this->store->whileJobOwned(
                $rowId,
                $listener,
                $token,
                static fn (): bool => as_schedule_single_action(
                    time() + $wait,
                    self::RECORD,
                    [$rowId, $listener, $token, $status, $code ?? '', $delay, $deferral],
                    self::GROUP,
                ) > 0,
            );
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<int> */
    private function retryDelays(string $listener): array
    {
        try {
            $delays = apply_filters('fame_lahjoitukset_webhooks/retry_delays', self::RETRY_DELAYS, $listener);
            if (is_array($delays)) {
                return array_values(array_filter($delays, static fn (mixed $delay): bool => is_int($delay) && $delay >= 0));
            }
        } catch (Throwable) {
            self::log('retry_configuration_failed');
        }

        return self::RETRY_DELAYS;
    }

    private function notify(string $hook, Event|string ...$args): void
    {
        try {
            do_action($hook, ...$args);
        } catch (Throwable) {
            self::log('observer_failed');
        }
    }

    private static function log(string $code): void
    {
        error_log('Lahjoitin Webhooks: ' . $code);
    }
}
