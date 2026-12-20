<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset;

use Fame\WordPress\Lahjoitukset\Attributes\Action;
use Fame\WordPress\Lahjoitukset\Attributes\Filter;
use Fame\WordPress\Lahjoitukset\DI\ContainerInjectionInterface;
use Psr\Container\ContainerInterface;

/**
 * Gutenberg component.
 */
class Blocks implements ComponentInterface, ContainerInjectionInterface
{
    private const DONATION_FORM = 'famehelsinki/donation-form';

    /** Blocks whose view script calls the backend from the browser. */
    private const BACKEND_BLOCKS = [self::DONATION_FORM, 'famehelsinki/campaign-progress'];

	/**
	 * Constructs a new instance.
	 */
	public final function __construct(private Settings $settings)
	{
	}


	/**
	 * {@inheritDoc}
	 */
	public static function create(ContainerInterface $container): self
	{
		return new static(
			$container->get(Settings::class),
		);
	}

	/**
	 * Called when block is registered.
	 */
	public function onBlockRegister(\WP_Block_Type $block): void
	{
		$langPath = LAHJOITUKSET_PLUGIN_PATH . 'languages';

		// Register translations for all editor scripts.
		foreach ($block->editor_script_handles as $handle) {
			wp_set_script_translations($handle, 'fame_lahjoitukset', $langPath);
		}

		// Register translations for frontend scripts that have a valid registered src.
		// Handles with an empty src (e.g. block.json references a file that was not built)
		// trigger warnings in load_script_textdomain when wp_parse_url gets a bare domain URL.
		$wpScripts = wp_scripts();
		foreach ([...$block->view_script_handles, ...$block->script_handles] as $handle) {
			if (!empty($wpScripts->registered[$handle]->src ?? '')) {
				wp_set_script_translations($handle, 'fame_lahjoitukset', $langPath);
			}
		}

		if (in_array($block->name, self::BACKEND_BLOCKS, true)) {
			if (empty($block->view_script_handles)) {
				return;
			}

			$viewScript = reset($block->view_script_handles);

			wp_localize_script($viewScript, 'fame_lahjoitukset', [
				'backend_url' => $this->settings->getBackendUrl(),
				'slug'        => $this->settings->getSlug(),
			]);
		}
	}


    /**
     * Load the plugin text domain with locale fallback support.
     *
     * WordPress's automatic plugin translation loading only looks in WP_LANG_DIR
     * and only resolves the exact locale. This method loads from the plugin's own
     * languages/ directory and falls back from a short locale (e.g. "fi") to its
     * full-locale variant (e.g. "fi_FI"), and vice versa, so the plugin works on
     * sites regardless of whether they use the short or full form.
     */
    #[Action('init')]
    public function loadTextdomain(): void
    {
        $locale  = determine_locale();
        $langDir = LAHJOITUKSET_PLUGIN_PATH . 'languages';

        foreach ($this->buildLocaleFallbacks($locale, $langDir) as $candidate) {
            if (load_textdomain('fame_lahjoitukset', "$langDir/fame_lahjoitukset-$candidate.mo", $candidate)) {
                return;
            }
        }
    }

    /**
     * Resolve script (JSON) translations across short/full locale forms.
     *
     * WordPress picks the script translation file by an exact locale-string
     * match ("{domain}-{locale}-{md5}.json") and does no short/full fallback
     * of its own. We only ship full-locale files (e.g. fi_FI), so when a site
     * reports a short locale (e.g. fi) the expected file is missing. This
     * mirrors the fallback loadTextdomain() already does for PHP .mo files.
     *
     * @param string|false $file
     *   Translation file path WordPress resolved, or false if there is none.
     * @param string $handle
     *   Script handle (unused).
     * @param string $domain
     *   Text domain.
     *
     * @return string|false
     *   An existing file for a fallback locale, or the original value.
     */
    #[Filter('load_script_translation_file', acceptedArgs: 3)]
    public function filterScriptTranslationFile(string|false $file, string $handle, string $domain): string|false
    {
        if ($domain !== 'fame_lahjoitukset' || !is_string($file) || $file === '' || is_readable($file)) {
            return $file;
        }

        $locale = determine_locale();

        foreach ($this->buildLocaleFallbacks($locale, dirname($file)) as $candidate) {
            if ($candidate === $locale) {
                continue;
            }

            $alt = str_replace("-$locale-", "-$candidate-", $file);

            if ($alt !== $file && is_readable($alt)) {
                return $alt;
            }
        }

        return $file;
    }

    /**
     * Returns locale candidates to try, most specific first.
     *
     * We ship only full-locale files (e.g. fi_FI), so the only mismatch to
     * resolve is a site reporting the short form:
     *
     * - fi_FI  →  [fi_FI]            (exact file is shipped)
     * - fi     →  [fi, fi_FI]        (fi_FI discovered by scanning available .mo files)
     */
    /** @return string[] */
    private function buildLocaleFallbacks(string $locale, string $langDir): array
    {
        $locales = [$locale];

        // Short locale: scan for the full-locale .mo files we ship (fi → fi_FI).
        if (!str_contains($locale, '_')) {
            $pattern = $langDir . '/fame_lahjoitukset-' . $locale . '_*.mo';
            foreach (glob($pattern) ?: [] as $file) {
                $locales[] = substr(basename($file, '.mo'), strlen('fame_lahjoitukset-'));
            }
        }

        return array_unique($locales);
    }

    /**
     * Enable native style controls through the theme data used by Global Styles.
     */
    #[Filter('wp_theme_json_data_theme')]
    public function enableDonationFormStyles(\WP_Theme_JSON_Data $themeData): \WP_Theme_JSON_Data
    {
        $supports = [
            'color' => ['background' => true, 'custom' => true],
            'spacing' => ['padding' => true, 'customSpacingSize' => true],
            'border' => ['color' => true, 'radius' => true, 'style' => true, 'width' => true],
        ];
        if (!$this->hasDonationFormPalette($themeData)) {
            $supports['color']['defaultPalette'] = true;
        }

        return $themeData->update_with([
            'version' => 3,
            'settings' => ['blocks' => [self::DONATION_FORM => $supports]],
        ]);
    }

    private function hasDonationFormPalette(\WP_Theme_JSON_Data $themeData): bool
    {
        $theme = wp_get_theme();
        $settings = $themeData->get_data()['settings'] ?? [];
        $parentSettings = [];

        // WordPress merges parent settings and legacy theme supports after this filter.
        $parent = $theme->parent();
        if ($parent) {
            $file = $parent->get_file_path('theme.json');
            if (is_readable($file)) {
                $parentConfig = wp_json_file_decode($file, ['associative' => true]);
                $parentSettings = $parentConfig['settings'] ?? [];
            }
        }

        $themePalette = $settings['blocks'][self::DONATION_FORM]['color']['palette']['theme']
            ?? $parentSettings['blocks'][self::DONATION_FORM]['color']['palette']
            ?? $settings['color']['palette']['theme']
            ?? $parentSettings['color']['palette']
            ?? get_theme_support('editor-color-palette')[0]
            ?? [];
        if ($themePalette) {
            return true;
        }

        $styles = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles($theme);
        $config = json_decode($styles['post_content'] ?? '{}', true);
        if (($config['isGlobalStylesUserThemeJSON'] ?? false) !== true) {
            return false;
        }

        $settings = $config['settings'] ?? [];
        return (bool) ($settings['blocks'][self::DONATION_FORM]['color']['palette']
            ?? $settings['color']['palette']
            ?? []);
    }

    /**
     * Init Gutenberg component.
     */
    #[Action('init')]
    public function registerBlockTypes(): void
    {
        if (file_exists(LAHJOITUKSET_PLUGIN_PATH . 'build/Blocks')) {
            $block_json_files = glob(LAHJOITUKSET_PLUGIN_PATH . 'build/Blocks/*/block.json');

            // Auto register all blocks found in the `build/blocks` folder.
            foreach ($block_json_files as $filename) {
                $block_folder = dirname($filename);

                // https://developer.wordpress.org/reference/functions/register_block_type/
                $block = register_block_type($block_folder);

                if ($block instanceof \WP_Block_Type) {
                    $this->onBlockRegister($block);
                }
            }
        }
    }
}
