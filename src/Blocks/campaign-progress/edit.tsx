import React, { useEffect, useRef, useState } from 'react'
import apiFetch from '@wordpress/api-fetch'
import { InspectorControls, useBlockProps } from '@wordpress/block-editor'
import { Notice, PanelBody, Placeholder, SelectControl, ToggleControl } from '@wordpress/components'
import { __, sprintf } from '@wordpress/i18n'
import { EditProps } from '../common/types.ts'
import type { Campaign } from './campaigns.ts'
import { renderProgress, type ProgressOptions } from './render-progress.ts'

type Attributes = ProgressOptions & { campaign: string }

function Preview({ campaign, options }: { campaign: Campaign; options: ProgressOptions }) {
	const ref = useRef<HTMLDivElement>(null)
	useEffect(() => {
		if (ref.current) renderProgress(ref.current, campaign, options)
	})
	return <div ref={ref} />
}

export default function Edit({
	attributes,
	setAttributes,
}: EditProps<Attributes>): React.JSX.Element {
	const { campaign: selected, ...options } = attributes
	// Null while the list is loading.
	const [campaigns, setCampaigns] = useState<Campaign[] | null>(null)
	const [failed, setFailed] = useState(false)

	useEffect(() => {
		let active = true
		apiFetch<Campaign[]>({ path: '/fame-lahjoitukset/v1/campaigns' })
			.then(list => active && setCampaigns(list))
			.catch(() => active && setFailed(true))
		return () => {
			active = false
		}
	}, [])

	const campaign = campaigns?.find(item => item.machine_name === selected)
	// Names are not unique, so the label also shows the machine name.
	const choices = (campaigns ?? []).map(item => ({
		value: item.machine_name,
		label: item.is_closed
			? sprintf(
					/* translators: 1: campaign name, 2: campaign machine name */
					__('%1$s (%2$s, ended)', 'fame_lahjoitukset'),
					item.name,
					item.machine_name
				)
			: `${item.name} (${item.machine_name})`,
	}))
	// Keep a saved campaign selected when the list does not contain it.
	if (selected && !campaign) choices.unshift({ value: selected, label: selected })

	const select = (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={__('Campaign', 'fame_lahjoitukset')}
			value={selected}
			options={[{ value: '', label: __('Select campaign', 'fame_lahjoitukset') }, ...choices]}
			onChange={(value: string) => setAttributes({ campaign: value })}
		/>
	)

	let message = ''
	if (failed) {
		message = __(
			'Campaigns could not be loaded. Check the organization slug in the plugin settings.',
			'fame_lahjoitukset'
		)
	} else if (campaigns && selected && !campaign) {
		message = __(
			'This campaign is not public or no longer exists. The block is hidden on the website.',
			'fame_lahjoitukset'
		)
	} else if (campaigns && !campaigns.length) {
		message = __(
			'There are no public campaigns. Add one in the Lahjoitin dashboard.',
			'fame_lahjoitukset'
		)
	}

	return (
		<>
			<InspectorControls>
				<PanelBody title={__('Settings', 'fame_lahjoitukset')}>
					{select}
					<ToggleControl
						label={__('Show campaign name', 'fame_lahjoitukset')}
						checked={options.showName}
						onChange={showName => setAttributes({ showName })}
					/>
					<ToggleControl
						label={__('Show amount raised', 'fame_lahjoitukset')}
						checked={options.showAmounts}
						onChange={showAmounts => setAttributes({ showAmounts })}
					/>
					<ToggleControl
						label={__('Show percentage', 'fame_lahjoitukset')}
						help={__('Shown only if the campaign has a goal.', 'fame_lahjoitukset')}
						checked={options.showPercent}
						onChange={showPercent => setAttributes({ showPercent })}
					/>
					<ToggleControl
						label={__('Show number of donors', 'fame_lahjoitukset')}
						checked={options.showDonors}
						onChange={showDonors => setAttributes({ showDonors })}
					/>
					<ToggleControl
						label={__('Show end date', 'fame_lahjoitukset')}
						help={__(
							'Shown only if the campaign has an end date.',
							'fame_lahjoitukset'
						)}
						checked={options.showEndDate}
						onChange={showEndDate => setAttributes({ showEndDate })}
					/>
				</PanelBody>
			</InspectorControls>

			<div {...useBlockProps({ className: 'fame-progress' })}>
				{campaign ? (
					<Preview campaign={campaign} options={options} />
				) : (
					<Placeholder
						icon="chart-bar"
						label={__('Campaign progress', 'fame_lahjoitukset')}
					>
						{message && (
							<Notice status="warning" isDismissible={false}>
								{message}
							</Notice>
						)}
						{select}
					</Placeholder>
				)}
			</div>
		</>
	)
}
