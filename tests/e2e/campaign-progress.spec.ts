import { test, expect } from '@wordpress/e2e-test-utils-playwright'

/**
 * The editor list comes from the fame-e2e-backend-mock mu-plugin. The browser
 * request to the backend is mocked with page.route().
 */
const campaign = {
	machine_name: 'Kevät 2026',
	name: 'Spring campaign',
	target_amount: '1000.00',
	current_amount: '250.00',
	donor_count: 12,
	external_amount: '0.00',
	external_donor_count: 0,
	end_date: null,
	is_closed: false,
}

test.describe('campaign progress', () => {
	test.beforeAll(async ({ requestUtils }) => {
		await requestUtils.rest({
			path: '/wp/v2/settings',
			method: 'POST',
			data: { slug: 'e2e-ok' },
		})
	})

	test('is added to the form and gets its numbers in the browser', async ({
		admin,
		editor,
		page,
	}) => {
		await admin.createNewPost({ title: 'Campaign progress e2e' })
		await editor.insertBlock({ name: 'famehelsinki/donation-form' })
		const form = editor.canvas.locator('[data-type="famehelsinki/donation-form"]')
		const amounts = form.locator('[data-type="famehelsinki/donation-amounts"]')
		await expect(amounts).toBeVisible()
		await editor.selectBlocks(amounts)
		await editor.clickBlockOptionsMenuItem('Add before')
		await page.locator('.block-editor-block-list__empty-block-inserter button').click()
		await page.getByRole('menuitem', { name: 'Campaign progress', exact: true }).click()

		const block = form.locator('[data-type="famehelsinki/campaign-progress"]')
		await block.getByLabel('Campaign', { exact: true }).selectOption(campaign.machine_name)
		await expect(block.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '10')

		const postId = await editor.publishPost()

		let respond = { status: 200, json: [campaign] as unknown }
		await page.route('**/campaigns/e2e-ok', route => route.fulfill(respond))
		await page.goto(`/?p=${postId}`)

		const progress = page.locator('form.fame-form .fame-progress')
		await expect(progress.getByText('Spring campaign')).toBeVisible()
		await expect(progress.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '25')
		await expect(progress.getByText('Raised: €250 / €1,000')).toBeVisible()
		await expect(progress.getByText('12 donors')).toBeVisible()
		await page.locator('.fame-form-container').screenshot({
			path: 'tests/e2e/artifacts/campaign-progress.png',
		})

		// The form stays usable when the numbers are not available.
		respond = { status: 500, json: {} }
		await page.reload()
		await expect(progress).toBeHidden()
		await expect(page.locator('form.fame-form button[type="submit"]')).toBeVisible()
	})
})
