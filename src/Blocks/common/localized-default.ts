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
