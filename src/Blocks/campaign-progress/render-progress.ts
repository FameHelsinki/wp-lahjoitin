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
	return new Intl.NumberFormat(locale, {
		style: 'currency',
		currency: 'EUR',
		minimumFractionDigits: Number.isInteger(amount) ? 0 : 2,
		maximumFractionDigits: 2,
	}).format(amount)
}

function formatDate(value: string, locale?: string): string {
	// The date has no time. Parse and format it in UTC to keep the same day.
	return new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeZone: 'UTC' }).format(
		new Date(`${value}T00:00:00Z`)
	)
}

function element(name: string, text = ''): HTMLDivElement {
	const node = document.createElement('div')
	node.className = `fame-progress__${name}`
	node.textContent = text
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
	const nodes: HTMLElement[] = []

	if (options.showName) nodes.push(element('name', campaign.name))

	if (percent !== null) {
		const value = Math.min(percent, 100)
		const bar = element('bar')
		bar.setAttribute('role', 'progressbar')
		bar.setAttribute('aria-label', campaign.name)
		bar.setAttribute('aria-valuemin', '0')
		bar.setAttribute('aria-valuemax', '100')
		bar.setAttribute('aria-valuenow', String(value))
		const fill = element('fill')
		fill.style.width = `${value}%`
		bar.append(fill)
		nodes.push(bar)
	}

	const details = element('details')
	if (options.showAmounts) {
		const raised = formatEuros(campaign.current_amount, locale)
		details.append(
			element(
				'amounts',
				percent === null || campaign.target_amount === null
					? /* translators: %s: amount of money */
						sprintf(__('Raised: %s', 'fame_lahjoitukset'), raised)
					: sprintf(
							/* translators: %1$s: amount raised, %2$s: goal amount */
							__('Raised: %1$s / %2$s', 'fame_lahjoitukset'),
							raised,
							formatEuros(campaign.target_amount, locale)
						)
			)
		)
	}
	if (options.showPercent && percent !== null) {
		const text = new Intl.NumberFormat(locale, { style: 'percent' }).format(percent / 100)
		details.append(element('percent', text))
	}
	if (options.showDonors) {
		details.append(
			element(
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
			element(
				'end-date',
				campaign.is_closed
					? __('The campaign has ended', 'fame_lahjoitukset')
					: sprintf(
							/* translators: %s: last day of the campaign */
							__('Last day: %s', 'fame_lahjoitukset'),
							formatDate(campaign.end_date, locale)
						)
			)
		)
	}
	if (details.childElementCount) nodes.push(details)

	container.replaceChildren(...nodes)
}
