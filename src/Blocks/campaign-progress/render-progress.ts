import { __, _n, sprintf } from '@wordpress/i18n'
import type { Campaign } from './campaigns.ts'

export type ProgressOptions = {
	showName: boolean
	showAmounts: boolean
	showPercent: boolean
	showDonors: boolean
	showEndDate: boolean
}

/** Percentage of the goal, or null without a goal. Can be more than 100. */
export function progressPercent(campaign: Campaign): number | null {
	const target = Number(campaign.target_amount)
	if (!target) return null
	// Compare in cents. Round down, so that 100 % always means that the goal is reached.
	const cents = (value: number) => Math.round(value * 100)
	return Math.floor((cents(Number(campaign.current_amount)) * 100) / cents(target))
}

/** The page language, or undefined (browser default) when it is not a valid tag. */
function pageLocale(): string | undefined {
	try {
		return Intl.getCanonicalLocales(document.documentElement.lang)[0]
	} catch {
		return undefined
	}
}

function formatEuros(value: string, locale?: string): string {
	const amount = Number(value)
	const formatted = new Intl.NumberFormat(locale, {
		minimumFractionDigits: Number.isInteger(amount) ? 0 : 2,
		maximumFractionDigits: 2,
	}).format(amount)
	return `${formatted}\u00a0€`
}

function formatDate(value: string, locale?: string): string {
	// The date has no time. Parse and format it in UTC to keep the same day.
	const english = locale?.split('-')[0] === 'en'
	return new Intl.DateTimeFormat(english ? 'en-GB' : locale, {
		day: 'numeric',
		month: english ? 'short' : 'numeric',
		year: 'numeric',
		timeZone: 'UTC',
	}).format(new Date(`${value}T00:00:00Z`))
}

function element(name: string, text = ''): HTMLDivElement {
	const node = document.createElement('div')
	node.className = `fame-progress__${name}`
	node.textContent = text
	return node
}

function detail(name: 'donors' | 'end-date', text: string): HTMLDivElement {
	const node = element(name, text)
	const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
	svg.setAttribute('viewBox', '0 0 24 24')
	svg.setAttribute('aria-hidden', 'true')
	svg.setAttribute('focusable', 'false')
	const path = document.createElementNS('http://www.w3.org/2000/svg', 'path')
	path.setAttribute(
		'd',
		name === 'donors'
			? 'M5.5 7.5a3.5 3.5 0 1 0 7 0 3.5 3.5 0 1 0-7 0ZM2 20v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2M16 4a3.5 3.5 0 0 1 0 7M18 14a4 4 0 0 1 3.5 4v2'
			: 'M6 5h12a2.5 2.5 0 0 1 2.5 2.5v11A2.5 2.5 0 0 1 18 21H6a2.5 2.5 0 0 1-2.5-2.5v-11A2.5 2.5 0 0 1 6 5ZM7.5 3v4m9-4v4M3.5 10h17'
	)
	svg.append(path)
	node.prepend(svg)
	return node
}

/** Replaces the container content. The editor preview and the website share it. */
export function renderProgress(
	container: HTMLElement,
	campaign: Campaign,
	options: ProgressOptions
): void {
	const locale = pageLocale()
	const percent = progressPercent(campaign)
	const percentage =
		percent === null
			? ''
			: new Intl.NumberFormat(locale, { style: 'percent' }).format(percent / 100)
	const nodes: HTMLElement[] = []

	if (options.showName) nodes.push(element('name', campaign.name))

	const summary = element('summary')
	if (options.showAmounts) {
		const raised = formatEuros(campaign.current_amount, locale)
		const target = percent === null ? null : campaign.target_amount
		const amounts = element('amounts')
		const total = target
			? raised
			: /* translators: %s: amount of money */
				sprintf(__('Raised: %s', 'fame_lahjoitukset'), raised)
		amounts.append(element('raised', total))
		if (target) {
			const goal = sprintf(
				/* translators: %s: goal amount, after the amount raised */
				__('of %s raised', 'fame_lahjoitukset'),
				formatEuros(target, locale)
			)
			amounts.append(element('goal', goal))
		}
		summary.append(amounts)
	}
	if (options.showPercent && percentage) {
		const label = element('percent', percentage)
		// The progress bar already announces the percentage.
		label.setAttribute('aria-hidden', 'true')
		summary.append(label)
	}
	if (summary.childElementCount) nodes.push(summary)

	if (percent !== null) {
		const value = Math.min(percent, 100)
		const bar = element('bar')
		bar.setAttribute('role', 'progressbar')
		bar.setAttribute('aria-label', campaign.name)
		bar.setAttribute('aria-valuemin', '0')
		bar.setAttribute('aria-valuemax', '100')
		bar.setAttribute('aria-valuenow', String(value))
		bar.setAttribute('aria-valuetext', percentage)
		const fill = element('fill')
		fill.style.inlineSize = `${value}%`
		bar.append(fill)
		nodes.push(bar)
	}

	const details = element('details')
	if (options.showDonors) {
		details.append(
			detail(
				'donors',
				sprintf(
					/* translators: %s: number of donors */
					_n('%s donor', '%s donors', campaign.donor_count, 'fame_lahjoitukset'),
					new Intl.NumberFormat(locale).format(campaign.donor_count)
				)
			)
		)
	}
	if (options.showEndDate && campaign.end_date) {
		details.append(
			detail(
				'end-date',
				campaign.is_closed
					? __('The campaign has ended', 'fame_lahjoitukset')
					: sprintf(
							/* translators: %s: last day of the campaign */
							__('Ends %s', 'fame_lahjoitukset'),
							formatDate(campaign.end_date, locale)
						)
			)
		)
	}
	if (details.childElementCount) nodes.push(details)

	container.replaceChildren(...nodes)
}
