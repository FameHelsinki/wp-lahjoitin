import React, { useState } from 'react'
import { __ } from '@wordpress/i18n'
import { InspectorControls, useBlockProps } from '@wordpress/block-editor'
import { PanelBody, TextControl, ToggleControl, Button } from '@wordpress/components'
import { EditProps } from '../common/types.ts'
import { localizedDefault, useEditableLabels } from '../common/localized-default.ts'
import { captionStrings } from '../common/strings.ts'

const MAX_CAMPAIGNS = 10

type Attributes = {
	campaigns: string[]
	label: string
	placeholder: string
	showLabel: boolean
}

export default function Edit({
	attributes,
	setAttributes,
}: EditProps<Attributes>): React.JSX.Element {
	const { campaigns, label, placeholder = '', showLabel } = attributes
	const strings = captionStrings('label')
	const translatedLabel = __('Campaign', 'fame_lahjoitukset')
	const localizedLabel = localizedDefault(label, 'Campaign', translatedLabel)
	const getLabelProps = useEditableLabels()
	const labelProps = getLabelProps(
		'label',
		label,
		next => setAttributes({ label: next }),
		'Campaign'
	)
	const defaultPlaceholder = __('Select campaign', 'fame_lahjoitukset')
	// Fewer than two campaigns means there is nothing to choose from: the value
	// is submitted with a hidden input and no label is rendered at all.
	const visible = campaigns.length > 1

	const [newCampaign, setNewCampaign] = useState('')

	const addCampaign = () => {
		const trimmed = newCampaign.trim()
		if (!trimmed || campaigns.length >= MAX_CAMPAIGNS) return
		setAttributes({ campaigns: [...campaigns, trimmed] })
		setNewCampaign('')
	}

	const removeCampaign = (index: number) => {
		setAttributes({ campaigns: campaigns.filter((_, i) => i !== index) })
	}

	return (
		<>
			<InspectorControls>
				<PanelBody title={__('Settings', 'fame_lahjoitukset')}>
					<ToggleControl
						label={strings.visibilityLabel}
						help={strings.visibilityHelp}
						checked={showLabel}
						disabled={!visible}
						onChange={value => setAttributes({ showLabel: value })}
					/>
					<TextControl
						label={strings.captionLabel}
						help={strings.captionHelp}
						placeholder={translatedLabel}
						{...labelProps}
						disabled={!visible}
					/>
					<TextControl
						label={__('Dropdown placeholder', 'fame_lahjoitukset')}
						value={placeholder}
						placeholder={defaultPlaceholder}
						onChange={value => setAttributes({ placeholder: value })}
					/>

					<div>
						<p style={{ marginBottom: 4 }}>{__('Campaigns', 'fame_lahjoitukset')}</p>
						{campaigns.map((campaign, index) => (
							<div
								key={index}
								style={{
									display: 'flex',
									alignItems: 'center',
									gap: 8,
									marginBottom: 4,
								}}
							>
								<span style={{ flex: 1 }}>{campaign}</span>
								<Button
									variant="secondary"
									size="small"
									onClick={() => removeCampaign(index)}
									aria-label={__('Remove campaign', 'fame_lahjoitukset')}
								>
									{__('Remove', 'fame_lahjoitukset')}
								</Button>
							</div>
						))}

						{campaigns.length < MAX_CAMPAIGNS ? (
							<div
								style={{
									display: 'flex',
									gap: 8,
									alignItems: 'flex-end',
									marginTop: 8,
								}}
							>
								<div style={{ flex: 1 }}>
									<TextControl
										__next40pxDefaultSize
										__nextHasNoMarginBottom
										label={__('New campaign', 'fame_lahjoitukset')}
										value={newCampaign}
										onChange={setNewCampaign}
										onKeyDown={(e: React.KeyboardEvent) => {
											if (e.key === 'Enter') {
												e.preventDefault()
												addCampaign()
											}
										}}
									/>
								</div>
								<Button
									__next40pxDefaultSize
									variant="primary"
									onClick={addCampaign}
									disabled={!newCampaign.trim()}
								>
									{__('Add', 'fame_lahjoitukset')}
								</Button>
							</div>
						) : (
							<p style={{ color: '#757575', fontSize: 12, marginTop: 8 }}>
								{__('Maximum of 10 campaigns reached.', 'fame_lahjoitukset')}
							</p>
						)}
					</div>
				</PanelBody>
			</InspectorControls>

			<div {...useBlockProps()}>
				<div className="fame-form__group">
					{!visible ? (
						<div>
							<div className="fame-form__label">
								{localizedLabel}
								{campaigns.length === 1 ? `: ${campaigns[0]}` : ''} (
								{__('hidden', 'fame_lahjoitukset')})
							</div>
							<p className="fame-form__hidden-help">
								{campaigns.length === 1
									? __(
											'Hidden because only one campaign is configured.',
											'fame_lahjoitukset'
										)
									: __(
											'Hidden because no campaigns are configured.',
											'fame_lahjoitukset'
										)}
							</p>
						</div>
					) : (
						<>
							{showLabel && (
								<label htmlFor="campaigns-preview" className="fame-form__label">
									{localizedLabel}
								</label>
							)}
							<select
								id="campaigns-preview"
								className="fame-form__input"
								aria-label={showLabel ? undefined : localizedLabel}
								defaultValue=""
								disabled
							>
								<option value="">{placeholder.trim() || defaultPlaceholder}</option>
								{campaigns.map((campaign, index) => (
									<option key={index} value={campaign}>
										{campaign}
									</option>
								))}
							</select>
						</>
					)}
				</div>
			</div>
		</>
	)
}
