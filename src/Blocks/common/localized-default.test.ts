import { describe, test, expect } from '@jest/globals'
import { editableValue, localizedDefault } from './localized-default.ts'

describe('localized defaults', () => {
	test('renders the translated default for empty and legacy values', () => {
		expect(localizedDefault('', 'Donation type', 'Lahjoitustyyppi')).toBe('Lahjoitustyyppi')
		expect(localizedDefault('Donation type', 'Donation type', 'Lahjoitustyyppi')).toBe(
			'Lahjoitustyyppi'
		)
		expect(localizedDefault('Oma', 'Donation type', 'Lahjoitustyyppi')).toBe('Oma')
	})

	test('keeps an emptied editable field empty', () => {
		expect(editableValue('', 'Donation type')).toBe('')
		expect(editableValue(undefined, 'Donation type')).toBe('')
	})

	test('reads legacy defaults as empty in editable fields', () => {
		expect(editableValue('Amount', 'Amount', 'Donation amount')).toBe('')
		expect(editableValue('Donation amount', 'Amount', 'Donation amount')).toBe('')
	})

	test('keeps a custom value as typed', () => {
		expect(editableValue('D', 'Donation type')).toBe('D')
	})
})
