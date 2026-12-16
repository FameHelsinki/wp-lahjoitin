import React from 'react'
import { __ } from '@wordpress/i18n'
import { RichText, useBlockProps, InspectorControls } from '@wordpress/block-editor'
import { PanelBody, TextControl } from '@wordpress/components'
import { EditProps } from '../common/types.ts'
import { useCurrentDonationType } from '../common/donation-type.ts'
import { editableValue, localizedDefault } from '../common/localized-default.ts'

type DonationType = 'single' | 'recurring'
type DonationTypeOrUnknown = DonationType | undefined

type Attributes = {
	submitLabel?: string
	submitLabelSingle?: string
	submitLabelRecurring?: string
}

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-edit-save/#edit
 */
export default function Edit({
	attributes,
	setAttributes,
	clientId,
}: EditProps<Attributes>): React.JSX.Element {
	const translatedDonate = __('Donate', 'fame_lahjoitukset')
	const submitLabel = localizedDefault(attributes.submitLabel, 'Donate', translatedDonate)

	const currentTypeRaw = useCurrentDonationType(clientId)
	const currentType: DonationTypeOrUnknown =
		currentTypeRaw === 'single' || currentTypeRaw === 'recurring' ? currentTypeRaw : undefined

	const editableSubmitLabel = editableValue(attributes.submitLabel, 'Donate')
	const editableSubmitLabelSingle = editableValue(attributes.submitLabelSingle, 'Donate')
	const editableSubmitLabelRecurring = editableValue(attributes.submitLabelRecurring, 'Donate')

	const getEditableLabelForType = (type: DonationTypeOrUnknown) => {
		if (type === 'single') return editableSubmitLabelSingle
		if (type === 'recurring') return editableSubmitLabelRecurring
		return editableSubmitLabel
	}

	const setLabelForType = (type: DonationTypeOrUnknown, value: string) => {
		if (type === 'single') {
			setAttributes({ submitLabelSingle: value })
			return
		}
		if (type === 'recurring') {
			setAttributes({ submitLabelRecurring: value })
			return
		}
		setAttributes({ submitLabel: value })
	}

	return (
		<>
			<InspectorControls>
				<PanelBody title={__('Button labels', 'fame_lahjoitukset')}>
					<TextControl
						label={__('Single button text', 'fame_lahjoitukset')}
						placeholder={submitLabel}
						value={editableSubmitLabelSingle}
						onChange={value => setAttributes({ submitLabelSingle: value })}
					/>
					<TextControl
						label={__('Recurring button text', 'fame_lahjoitukset')}
						placeholder={submitLabel}
						value={editableSubmitLabelRecurring}
						onChange={value => setAttributes({ submitLabelRecurring: value })}
					/>
				</PanelBody>
			</InspectorControls>

			<div {...useBlockProps({ className: 'fame-form__controls' })}>
				<RichText
					multiline={false}
					tagName="button"
					className="wp-element-button is-primary"
					allowedFormats={[]}
					onChange={value => setLabelForType(currentType, value)}
					placeholder={currentType ? submitLabel : translatedDonate}
					value={getEditableLabelForType(currentType)}
				/>
			</div>
		</>
	)
}
