module.exports = {
	preset: '@wordpress/jest-preset-default',
	transform: {
		'\\.[jt]sx?$': ['babel-jest', { presets: ['@wordpress/babel-preset-default'] }],
	},
	moduleNameMapper: {
		'^@wordpress/block-editor$':
			'<rootDir>/src/Blocks/common/__mocks__/wordpress-block-editor.js',
	},
}
