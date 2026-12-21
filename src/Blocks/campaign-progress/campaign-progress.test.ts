/* eslint-disable no-console */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals'
import type { Campaign } from './campaigns.ts'
import { initProgressBlocks } from './init.ts'
import { progressPercent, renderProgress } from './render-progress.ts'

const campaign: Campaign = {
	machine_name: 'Kevät 2026',
	name: 'Spring <b>2026</b>',
	target_amount: '1000.00',
	current_amount: '250.50',
	donor_count: 1,
	end_date: '2026-12-31',
	is_closed: false,
}
const all = {
	showName: true,
	showAmounts: true,
	showPercent: true,
	showDonors: true,
	showEndDate: true,
}

const text = (root: ParentNode, name: string) =>
	root.querySelector(`.fame-progress__${name}`)?.textContent

beforeEach(() => {
	document.documentElement.lang = 'en-US'
	document.body.innerHTML = ''
})

describe('progressPercent', () => {
	it.each([
		['0.00', '1000.00', 0],
		['999.99', '1000.00', 99],
		['0.29', '1.00', 29],
		['1500.00', '1000.00', 150],
		['10.00', null, null],
	])('%s of %s is %s', (current, target, expected) => {
		expect(
			progressPercent({ ...campaign, current_amount: current, target_amount: target })
		).toBe(expected)
	})
})

describe('renderProgress', () => {
	it('shows all details and escapes the name', () => {
		const root = document.createElement('div')
		renderProgress(root, campaign, all)

		expect(text(root, 'name')).toBe('Spring <b>2026</b>')
		expect(text(root, 'raised')).toBe('250.50\u00a0€')
		expect(text(root, 'goal')).toBe('of 1,000\u00a0€ raised')
		expect(text(root, 'percent')).toBe('25%')
		expect(text(root, 'donors')).toBe('1 donor')
		expect(text(root, 'end-date')).toBe('Ends 31 Dec 2026')
		expect(root.querySelectorAll('svg[aria-hidden="true"]')).toHaveLength(2)
		expect(root.querySelector('[role="progressbar"]')?.getAttribute('aria-valuenow')).toBe('25')
	})

	it('limits the bar to 100 but shows the real percentage', () => {
		const root = document.createElement('div')
		renderProgress(root, { ...campaign, current_amount: '1500.00' }, all)

		expect(text(root, 'percent')).toBe('150%')
		expect(root.querySelector('[role="progressbar"]')?.getAttribute('aria-valuetext')).toBe(
			'150%'
		)
		expect(root.querySelector<HTMLElement>('.fame-progress__fill')?.style.inlineSize).toBe(
			'100%'
		)
	})

	it('keeps the percentage and date independent of the amounts and donor count', () => {
		document.documentElement.lang = 'fi-FI'
		const root = document.createElement('div')
		renderProgress(root, campaign, { ...all, showAmounts: false, showDonors: false })

		expect(text(root, 'amounts')).toBeUndefined()
		expect(text(root, 'percent')).toMatch(/25\s%/)
		expect(text(root, 'donors')).toBeUndefined()
		expect(text(root, 'end-date')).toBe('Ends 31.12.2026')
	})

	it('keeps a named bar without empty rows when all display options are off', () => {
		const root = document.createElement('div')
		renderProgress(root, campaign, {
			showName: false,
			showAmounts: false,
			showPercent: false,
			showDonors: false,
			showEndDate: false,
		})

		expect(root.childElementCount).toBe(1)
		expect(root.querySelector('[role="progressbar"]')?.getAttribute('aria-label')).toBe(
			campaign.name
		)
	})

	it.each([
		['en-US', '13,450.50'],
		['fi-FI', '13\u00a0450,50'],
		['sv-SE', '13\u00a0450,50'],
	])('shows only the localized amount raised without a goal in %s', (locale, amount) => {
		document.documentElement.lang = locale
		const root = document.createElement('div')
		renderProgress(root, { ...campaign, current_amount: '13450.50', target_amount: null }, all)

		expect(root.querySelector('[role="progressbar"]')).toBeNull()
		expect(text(root, 'percent')).toBeUndefined()
		expect(text(root, 'amounts')).toBe(`Raised: ${amount}\u00a0€`)
	})

	it('marks an ended campaign and obeys the options', () => {
		const root = document.createElement('div')
		renderProgress(root, { ...campaign, is_closed: true }, { ...all, showName: false })

		expect(text(root, 'end-date')).toBe('The campaign has ended')
		expect(text(root, 'name')).toBeUndefined()
	})

	it('accepts an invalid page language', () => {
		document.documentElement.lang = 'not_a_language'
		const root = document.createElement('div')
		renderProgress(root, campaign, all)
		expect(text(root, 'amounts')).toContain('250')
	})
})

describe('initProgressBlocks', () => {
	const fetchMock = jest.fn<(...args: unknown[]) => Promise<unknown>>()
	const originalFetch = global.fetch
	const originalConsoleError = console.error

	function addBlock(name: string): HTMLElement {
		const block = document.createElement('div')
		block.className = 'fame-progress fame-progress--loading'
		block.dataset.campaign = name
		block.dataset.options = JSON.stringify(all)
		document.body.append(block)
		return block
	}

	beforeEach(() => {
		window.fame_lahjoitukset = { backend_url: 'https://api.example/', slug: 'org' }
		global.fetch = fetchMock as unknown as typeof fetch
		AbortSignal.timeout ??= () => new AbortController().signal
		console.error = jest.fn()
	})
	afterEach(() => {
		fetchMock.mockReset()
		global.fetch = originalFetch
		console.error = originalConsoleError
	})

	it('fills all blocks from one request and hides unknown campaigns', async () => {
		fetchMock.mockResolvedValue({ ok: true, json: async () => [campaign] })
		const known = addBlock('Kevät 2026')
		const again = addBlock('Kevät 2026')
		// Machine names are case-sensitive.
		const unknown = addBlock('kevät 2026')

		await initProgressBlocks()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(fetchMock).toHaveBeenCalledWith(
			'https://api.example/campaigns/org',
			expect.anything()
		)
		expect(text(known, 'percent')).toBe('25%')
		expect(text(again, 'percent')).toBe('25%')
		expect(unknown.hidden).toBe(true)
		expect(known.classList.contains('fame-progress--loading')).toBe(false)
	})

	it('hides the block when the backend fails', async () => {
		fetchMock.mockResolvedValue({ ok: false, status: 500 })
		const block = addBlock('Kevät 2026')

		await initProgressBlocks()

		expect(block.hidden).toBe(true)
		expect(console.error).toHaveBeenCalled()
	})

	it('does not call the backend without blocks', async () => {
		await initProgressBlocks()
		expect(fetchMock).not.toHaveBeenCalled()
	})
})
