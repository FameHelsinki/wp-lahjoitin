import { spawnSync } from 'node:child_process'
import {
	copyFileSync,
	mkdirSync,
	mkdtempSync,
	readdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, join, resolve } from 'node:path'

const languages = resolve('languages')
// Match generated catalogs, including the names previously prefixed by WP-CLI 3.
const lahjoitinJsonName = /^((?:famelahjoitukset-)?fame_lahjoitukset-[\w@-]+)-[a-f0-9]{32}\.json$/
const temporaryDirectory = mkdtempSync(join(tmpdir(), 'lahjoitin-i18n-'))
const temporarySources = join(temporaryDirectory, 'po')
const temporaryOutput = join(temporaryDirectory, 'output')

try {
	mkdirSync(temporarySources)
	mkdirSync(temporaryOutput)
	const sourceFiles = readdirSync(languages, { withFileTypes: true })
		.filter(file => file.isFile() && file.name.endsWith('.po'))
		.map(file => file.name)
	for (const filename of sourceFiles) {
		const po = readFileSync(join(languages, filename), 'utf8')
		// The PO filename already includes the domain used by WordPress.
		// WP-CLI 3 can prepend another domain from this header.
		const source = po.replace(/^msgid ""\r?\nmsgstr ""\r?\n(?:"[^\r\n]*"\r?\n)*/m, header =>
			header.replace(/^"X-Domain:[^\r\n]*"\r?\n/m, '')
		)
		writeFileSync(join(temporarySources, filename), source)
	}

	const result = spawnSync('wp', ['i18n', 'make-json', temporarySources, temporaryOutput], {
		stdio: 'inherit',
	})
	if (result.error) throw result.error
	process.exitCode = result.status ?? 1
	if (result.status === 0) {
		// WP-CLI 2 can also write MO files during extraction. Keep the catalogs
		// that make-mo already compiled from the full translation sources.
		const generatedFiles = new Set(
			readdirSync(temporaryOutput, { withFileTypes: true })
				.filter(file => file.isFile() && file.name.endsWith('.json'))
				.map(file => file.name)
		)
		if (generatedFiles.size === 0) {
			throw new Error('WP-CLI did not generate any JavaScript translation JSON files.')
		}
		const generatedCatalogs = new Set(
			Array.from(generatedFiles, filename => filename.match(lahjoitinJsonName)?.[1])
		)
		const missingSources = sourceFiles.filter(
			filename =>
				filename.startsWith('fame_lahjoitukset-') &&
				!generatedCatalogs.has(basename(filename, '.po'))
		)
		if (missingSources.length > 0) {
			throw new Error(
				`WP-CLI did not generate JavaScript translation JSON files for ${missingSources.join(', ')}.`
			)
		}
		for (const filename of generatedFiles) {
			copyFileSync(join(temporaryOutput, filename), join(languages, filename))
		}
		// Prune old catalogs only after all new catalogs were copied successfully.
		for (const file of readdirSync(languages, { withFileTypes: true })) {
			if (
				file.isFile() &&
				lahjoitinJsonName.test(file.name) &&
				!generatedFiles.has(file.name)
			) {
				rmSync(join(languages, file.name), { force: true })
			}
		}
	}
} finally {
	rmSync(temporaryDirectory, { recursive: true, force: true })
}
