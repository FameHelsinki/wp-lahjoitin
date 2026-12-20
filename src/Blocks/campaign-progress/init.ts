import { fetchPublicCampaigns } from './campaigns.ts'
import { renderProgress } from './render-progress.ts'

/**
 * Fills all progress blocks on the page from one backend request. A block
 * without data is hidden: the donation form must work without the numbers.
 */
export async function initProgressBlocks(): Promise<void> {
	const blocks = [...document.querySelectorAll<HTMLElement>('.fame-progress[data-campaign]')]
	if (!blocks.length) return

	try {
		const { backend_url: backendUrl, slug } = window.fame_lahjoitukset || {}
		if (!backendUrl || !slug) throw new Error('Backend URL or slug is missing')

		const campaigns = await fetchPublicCampaigns(backendUrl, slug)
		for (const block of blocks) {
			const campaign = campaigns.find(item => item.machine_name === block.dataset.campaign)
			if (campaign) {
				renderProgress(block, campaign, JSON.parse(block.dataset.options ?? '{}'))
			} else {
				block.hidden = true
			}
		}
	} catch (error) {
		// eslint-disable-next-line no-console
		console.error('Campaign progress could not be loaded', error)
		blocks.forEach(block => {
			block.hidden = true
		})
	} finally {
		blocks.forEach(block => block.classList.remove('fame-progress--loading'))
	}
}
