import { useState } from 'react'

/**
 * Use a translated default until the editor saves a genuinely custom value.
 * Legacy English defaults are treated as unsaved defaults for backwards compatibility.
 */
export function localizedDefault(
	value: string | undefined,
	legacyDefault: string,
	translatedDefault: string
): string {
	const trimmed = value?.trim() ?? ''
	return trimmed === '' || trimmed === legacyDefault ? translatedDefault : value!
}

/**
 * Like localizedDefault(), but keeps the field empty so the default shows as a placeholder.
 */
export function editableValue(value: string | undefined, ...legacyDefaults: string[]): string {
	const trimmed = value?.trim() ?? ''
	return trimmed === '' || legacyDefaults.includes(trimmed) ? '' : value!
}

/**
 * The canvas and inspector share the last input for each label. Preserve it
 * while typing "Donate!", but show legacy defaults restored by Undo as placeholders.
 */
export function useEditableLabels() {
	const [lastInput, setLastInput] = useState<Record<string, string>>({})

	return (
		key: string,
		value: string | undefined,
		onChange: (text: string) => void,
		...defaults: string[]
	) => {
		return {
			value:
				value !== undefined && lastInput[key] === value
					? value
					: editableValue(value, ...defaults),
			onChange(text: string) {
				setLastInput(previous => ({ ...previous, [key]: text }))
				onChange(text)
			},
		}
	}
}
