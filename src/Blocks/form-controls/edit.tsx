import React from 'react'
import { __ } from '@wordpress/i18n'
import { RichText, useBlockProps, InspectorControls } from '@wordpress/block-editor'
import { PanelBody, TextControl } from '@wordpress/components'
import { EditProps } from '../common/types.ts'
import { useCurrentDonationType } from '../common/donation-type.ts'
import { localizedDefault, useEditableLabels } from '../common/localized-default.ts'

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

	const currentType = useCurrentDonationType(clientId)
	const getLabelProps = useEditableLabels()
	const buttonLabel = (key: keyof Attributes) =>
		getLabelProps(key, attributes[key], value => setAttributes({ [key]: value }), 'Donate')
	const single = buttonLabel('submitLabelSingle')
	const recurring = buttonLabel('submitLabelRecurring')
	const hasType = currentType === 'single' || currentType === 'recurring'
	const current = hasType ? { single, recurring }[currentType] : buttonLabel('submitLabel')

	return (
		<>
			<InspectorControls>
				<PanelBody title={__('Button labels', 'fame_lahjoitukset')}>
					<TextControl
						label={__('Single button text', 'fame_lahjoitukset')}
						placeholder={submitLabel}
						{...single}
					/>
					<TextControl
						label={__('Recurring button text', 'fame_lahjoitukset')}
						placeholder={submitLabel}
						{...recurring}
					/>
				</PanelBody>
			</InspectorControls>

			<div {...useBlockProps({ className: 'fame-form__controls' })}>
				<RichText
					multiline={false}
					tagName="button"
					className="wp-element-button is-primary"
					allowedFormats={[]}
					{...current}
					placeholder={hasType ? submitLabel : translatedDonate}
				/>
			</div>
		</>
	)
}
