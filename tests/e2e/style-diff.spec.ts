import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import type { Locator, Page } from '@playwright/test'
import { test, expect } from '@wordpress/e2e-test-utils-playwright'

/**
 * Computed-style snapshot and diff for CSS refactors that must not change the
 * look of the blocks (for example, a rename of custom properties).
 *
 * The spec runs only when STYLE_DIFF is set:
 *
 *   npm run build && STYLE_DIFF=before npx playwright test style-diff
 *   # make the change
 *   npm run build && STYLE_DIFF=after npx playwright test style-diff
 *
 * "before" writes tests/e2e/artifacts/style-diff/before.json. "after" writes
 * after.json, compares it with before.json, writes diff.txt and fails when a
 * computed value is different. Custom properties (--*) are not compared,
 * because a rename changes them on purpose. Only the values that use them are
 * compared.
 *
 * The "theme-vars" scenarios add theme-like custom properties on :root, to
 * show the places where theme variables leak into the blocks.
 */

const mode = process.env.STYLE_DIFF
const outDir = resolve('tests/e2e/artifacts/style-diff')

const campaign = {
	machine_name: 'Kevät 2026',
	name: 'Spring campaign',
	target_amount: '1000.00',
	current_amount: '250.00',
	donor_count: 12,
	external_amount: '0.00',
	external_donor_count: 0,
	end_date: '2026-12-31',
	is_closed: false,
}

/** Custom properties that themes often define. */
const themeVars = `:root {
	--primary-color: rgb(255 0 255);
	--secondary-color: rgb(0 255 255);
	--third-color: rgb(255 128 0);
	--button-border-color: rgb(0 0 255);
	--border-radius: 21px;
	--border-width: 7px;
	--text-field-border-radius: 13px;
	--section-label-color: rgb(0 128 0);
	--section-label-font-size: 3em;
	--section-label-font-weight: 100;
	--hover-lighten: 90%;
	--amount-cols: 1;
	--progress-accent: rgb(128 0 128);
}`

/** Remove motion so hover and focus values are final when they are read. */
const noMotion = `*, *::before, *::after {
	transition: none !important;
	animation: none !important;
	caret-color: transparent !important;
}`

const customForm = {
	formWidth: 'custom',
	formMaxWidth: 520,
	colsDesktop: 2,
	primaryColor: 'rgb(30 60 90)',
	secondaryColor: '#fafafa',
	buttonBorderColor: 'hsl(200 50% 40%)',
	thirdColor: '#2a9d8f',
	textFieldBorderRadius: '6px',
	borderRadius: '12px',
	borderWidth: '3px',
	dangerColor: '#e76f51',
	sectionLabelFontWeight: '700',
	sectionLabelColor: '#264653',
	sectionLabelFontSize: '1.5em',
}

type Snapshot = Record<string, Record<string, string>>

function find(blocks: any[], name: string): any {
	for (const block of blocks) {
		if (block.name === name) return block
		const child = find(block.innerBlocks ?? [], name)
		if (child) return child
	}
}

/**
 * Read the computed style of every element under each root, and of its
 * ::before and ::after pseudo-elements. Keys are DOM paths, so they stay the
 * same between runs when the markup does not change.
 */
async function capture(root: Locator, label: string): Promise<Snapshot> {
	const count = await root.count()
	const result: Snapshot = {}
	for (let i = 0; i < count; i++) {
		const part = await root.nth(i).evaluate((rootEl, prefix) => {
			const out: Record<string, Record<string, string>> = {}
			const read = (style: CSSStyleDeclaration) => {
				const values: Record<string, string> = {}
				for (let j = 0; j < style.length; j++) {
					const name = style[j]
					if (!name.startsWith('--')) values[name] = style.getPropertyValue(name)
				}
				return values
			}
			const path = (el: Element) => {
				const parts: string[] = []
				let node: Element | null = el
				while (node && node !== rootEl.parentElement) {
					const parent: Element | null = node.parentElement
					const index = parent ? Array.from(parent.children).indexOf(node) : 0
					const cls = Array.from(node.classList)
						.filter(c => !/^(wp-elements|wp-container)-/.test(c))
						.join('.')
					parts.unshift(`${node.tagName.toLowerCase()}${cls ? '.' + cls : ''}:${index}`)
					node = parent
				}
				return parts.join(' > ')
			}
			for (const el of [rootEl, ...Array.from(rootEl.querySelectorAll('*'))]) {
				const key = `${prefix} | ${path(el)}`
				out[key] = read(getComputedStyle(el))
				for (const pseudo of ['::before', '::after']) {
					const style = getComputedStyle(el, pseudo)
					if (style.content && style.content !== 'none' && style.content !== 'normal') {
						out[`${key}${pseudo}`] = read(style)
					}
				}
			}
			return out
		}, `${label}#${i}`)
		Object.assign(result, part)
	}
	return result
}

async function mockCampaigns(page: Page) {
	await page.route('**/campaigns/e2e-ok', route => route.fulfill({ json: [campaign] }))
}

/** Capture the front end of one post in the default, hover, focus and invalid states. */
async function captureFront(page: Page, postId: number, label: string, theme: boolean) {
	await mockCampaigns(page)
	await page.goto(`/?p=${postId}`)
	await page.addStyleTag({ content: noMotion })
	if (theme) await page.addStyleTag({ content: themeVars })

	const roots = page.locator(
		'.fame-form-container, .wp-block-famehelsinki-campaign-progress:not(.fame-form-container *)'
	)
	const form = page.locator('form.fame-form--donations').first()
	await expect(form.locator('.fame-progress').getByRole('progressbar').first()).toBeVisible()
	await page.mouse.move(0, 0)

	const snap: Snapshot = {}
	Object.assign(snap, await capture(roots, `${label} default`))

	await form
		.locator('.donation-amounts .fame-form__label:not(:has(:checked)):visible')
		.first()
		.hover()
	Object.assign(snap, await capture(roots, `${label} hover-amount`))

	await form.locator('button[type="submit"]').hover()
	Object.assign(snap, await capture(roots, `${label} hover-submit`))
	await page.mouse.move(0, 0)

	await form.locator('input[name="email"]').focus()
	Object.assign(snap, await capture(roots, `${label} focus-email`))

	const recurring = form.locator('input[name="type"][value="recurring"]')
	if (await recurring.count()) {
		await recurring.check({ force: true })
		Object.assign(snap, await capture(roots, `${label} recurring`))
	}

	// The button has aria-disabled until the form is valid, but a click still validates it.
	await form.locator('button[type="submit"]').click({ force: true })
	await expect(form).toHaveClass(/was-validated/)
	await page.mouse.move(0, 0)
	await page.locator('body').focus()
	Object.assign(snap, await capture(roots, `${label} invalid`))

	return snap
}

/** Capture the editor view of the form, with no block selected. */
async function captureEditor(page: Page, admin: any, editor: any, postId: number, label: string) {
	await admin.editPost(postId)
	const form = editor.canvas.locator('[data-type="famehelsinki/donation-form"]').first()
	await expect(form).toBeVisible()
	await expect(form.locator('.fame-progress').getByRole('progressbar').first()).toBeVisible()
	await page.evaluate(() => {
		;(window as any).wp.data.dispatch('core/block-editor').clearSelectedBlock()
	})
	await editor.canvas.locator('body').evaluate((body: HTMLElement, css: string) => {
		const style = body.ownerDocument.createElement('style')
		style.textContent = css
		body.ownerDocument.head.append(style)
	}, noMotion)
	return capture(form, `${label} editor`)
}

async function createPost(
	admin: any,
	editor: any,
	page: Page,
	title: string,
	formAttributes: Record<string, unknown>
) {
	await admin.createNewPost({ title })
	await editor.insertBlock({ name: 'famehelsinki/donation-form', attributes: formAttributes })
	await expect(editor.canvas.locator('[data-type="famehelsinki/donation-amounts"]')).toBeVisible()
	await expect
		.poll(
			async () =>
				find(await editor.getBlocks({ full: true }), 'famehelsinki/donation-providers')
					.attributes.providers?.length ?? 0
		)
		.toBeGreaterThan(0)

	const blocks = await editor.getBlocks({ full: true })
	const column = find(blocks, 'core/column')
	const amounts = find(blocks, 'famehelsinki/donation-amounts')
	await page.evaluate(clientId => {
		;(window as any).wp.data
			.dispatch('core/block-editor')
			.updateBlockAttributes(clientId, { other: true })
	}, amounts.clientId)
	await editor.insertBlock(
		{ name: 'famehelsinki/contact-form', attributes: { contact: true } },
		{ clientId: column.clientId }
	)
	await editor.insertBlock(
		{ name: 'famehelsinki/campaign-progress', attributes: { campaign: campaign.machine_name } },
		{ clientId: column.clientId, index: 0 }
	)
	// A progress block outside the form shows what it reads from the theme.
	await editor.insertBlock({
		name: 'famehelsinki/campaign-progress',
		attributes: { campaign: campaign.machine_name },
	})
	return editor.publishPost()
}

function diff(before: Snapshot, after: Snapshot): string[] {
	const lines: string[] = []
	for (const key of new Set([...Object.keys(before), ...Object.keys(after)])) {
		const a = before[key]
		const b = after[key]
		if (!a || !b) {
			lines.push(`${a ? 'MISSING AFTER' : 'NEW AFTER'}: ${key}`)
			continue
		}
		for (const prop of new Set([...Object.keys(a), ...Object.keys(b)])) {
			if (a[prop] !== b[prop]) {
				lines.push(`${key}\n    ${prop}: ${a[prop] ?? '(none)'} -> ${b[prop] ?? '(none)'}`)
			}
		}
	}
	return lines
}

test.describe('computed-style diff', () => {
	test.skip(mode !== 'before' && mode !== 'after', 'Set STYLE_DIFF=before or STYLE_DIFF=after')
	test.setTimeout(5 * 60_000)
	test.use({ actionTimeout: 15_000 })

	test('blocks keep their computed styles', async ({ admin, editor, page, requestUtils }) => {
		await requestUtils.rest({
			path: '/wp/v2/settings',
			method: 'POST',
			data: { slug: 'e2e-ok' },
		})
		await mockCampaigns(page)

		const defaultsId = await createPost(admin, editor, page, 'Style diff defaults', {})
		const customId = await createPost(admin, editor, page, 'Style diff custom', customForm)

		const snapshot: Snapshot = {}
		for (const [label, id] of [
			['defaults', defaultsId],
			['custom', customId],
		] as const) {
			Object.assign(snapshot, await captureFront(page, id, label, false))
			Object.assign(snapshot, await captureFront(page, id, `${label} theme-vars`, true))
			Object.assign(snapshot, await captureEditor(page, admin, editor, id, label))
		}

		mkdirSync(outDir, { recursive: true })
		writeFileSync(resolve(outDir, `${mode}.json`), JSON.stringify(snapshot, null, '\t'))
		expect(Object.keys(snapshot).length).toBeGreaterThan(0)

		if (mode === 'after') {
			const before = JSON.parse(readFileSync(resolve(outDir, 'before.json'), 'utf8'))
			const lines = diff(before, snapshot)
			writeFileSync(resolve(outDir, 'diff.txt'), lines.join('\n') + '\n')
			expect(lines, `See ${resolve(outDir, 'diff.txt')}`).toEqual([])
		}
	})
})
