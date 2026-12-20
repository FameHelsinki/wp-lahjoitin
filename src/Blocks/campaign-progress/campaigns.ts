/** One entry of the backend's public `GET /campaigns/{slug}` list. */
export type Campaign = {
	machine_name: string
	name: string
	/** Decimal string, or null when the campaign has no goal. */
	target_amount: string | null
	/** Decimal string. Can be more than the target. */
	current_amount: string
	donor_count: number
	/** `YYYY-MM-DD`, or null when the campaign is open-ended. */
	end_date: string | null
	is_closed: boolean
}

const TIMEOUT_MS = 10_000

/** Gets the campaigns of an organization directly from the backend. */
export async function fetchPublicCampaigns(backendUrl: string, slug: string): Promise<Campaign[]> {
	const url = `${backendUrl.replace(/\/+$/, '')}/campaigns/${encodeURIComponent(slug)}`
	const response = await fetch(url, { signal: AbortSignal.timeout(TIMEOUT_MS) })
	if (!response.ok) {
		throw new Error(`Campaign request failed with status ${response.status}`)
	}
	return response.json()
}
