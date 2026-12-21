<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

class TemplateStyleReadTool extends AbstractTool
{
    public function getName(): string
    {
        return 'template/style-read';
    }

    public function getDescription(): string
    {
        return 'Reads the YOOtheme Pro Style state: active style and variation, variable overrides, custom Less, storage safety, available styles, compiled CSS freshness, and locally stored fonts. Read-only. If storage.write_safe is false, stop before Style writes. compiled.config_freshness is fresh/stale only with verified router provenance; external CSS writes are unknown. This host does not compile LESS.';
    }

    public function getSurface(): string
    {
        return 'essential';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'include_custom_less' => [
                    'type' => 'boolean',
                    'description' => 'Include the full custom Less source. Defaults to false; only its size is reported.',
                ],
                'include_overrides' => [
                    'type' => 'boolean',
                    'description' => 'Include the full map of Less variable overrides. Defaults to true.',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        $helper = new YoothemeStyleHelper();
        $status = $helper->status();

        if (!$status['installed']) {
            return ['error' => 'YOOtheme Pro is not installed.', 'code' => 'yootheme_missing'];
        }

        if (!$status['active']) {
            return ['error' => 'YOOtheme Pro is installed but not the active template.', 'code' => 'yootheme_inactive'];
        }

        $config = $helper->loadConfig();
        $compiled = $helper->compiledState();
        $overrides = $helper->overrides($config);
        $storage = $helper->styleStorageState();

        if (($arguments['include_overrides'] ?? true) === false) {
            unset($overrides['less']);
        }

        if (($arguments['include_custom_less'] ?? false) !== true) {
            unset($overrides['custom_less']);
        }

        return [
            'yootheme' => $status,
            'active' => $helper->activeStyle($config),
            'overrides' => $overrides,
            'available' => $helper->availableStyles(),
            'compiled' => $compiled,
            'snapshot_readiness' => $helper->snapshotReadiness(),
            'fonts' => $helper->fonts(),
            'child_theme' => $helper->childTheme(),
            'storage' => [
                'option' => $storage['source_option'],
                'active_option' => $storage['active_option'],
                'source_option' => $storage['source_option'],
                'key' => 'config',
                'format' => 'json_string',
                'inherited_from_parent' => $storage['inherited_from_parent'],
                'write_safe' => $storage['write_safe'],
                'reason' => $storage['reason'],
                'note' => 'Style configuration does not live in the "yootheme" option; that one holds Builder templates. Child themes store it in theme_mods_{stylesheet}, not the parent theme_mods_yootheme row.',
            ],
            'warnings' => $this->warnings($compiled, $helper->childTheme()),
            'etag' => $helper->etag($config, $compiled),
        ];
    }

    /**
     * @param array<string, mixed> $compiled
     * @param array<string, mixed> $childTheme
     * @return list<string>
     */
    private function warnings(array $compiled, array $childTheme): array
    {
        $warnings = [];

        if (($compiled['present'] ?? false) !== true) {
            $warnings[] = 'No compiled stylesheet found. The site has no Style CSS to serve.';

            return $warnings;
        }

        foreach (['ltr', 'rtl'] as $direction) {
            $state = $compiled[$direction];
            if ($state['status'] !== 'current') {
                $warnings[] = sprintf('Expected %s CSS %s: %s. Opening the Customizer may regenerate CSS.',
                    strtoupper($direction), $state['file'], $state['status']);
            }
        }

        if (($compiled['stale_sources'] ?? false) === true) {
            $warnings[] = sprintf(
                'The compiled CSS predates its own Less sources (newest: %s at %s). YOOtheme compiles in the browser, so the site keeps serving the older CSS until the customizer is opened and saved, or the style is recompiled.',
                (string) ($compiled['newest_source'] ?? 'unknown'),
                (string) ($compiled['newest_source_mtime'] ?? 'unknown')
            );
        }

        if (($compiled['config_freshness']['state'] ?? null) === 'stale') {
            $warnings[] = 'The stored Style config changed after the last router-controlled compile, while the compiled CSS artefacts still match that compile. Recompile before trusting the frontend result.';
        }

        if (($compiled['stale_version'] ?? false) === true) {
            $warnings[] = sprintf(
                'The compiled CSS was produced by YOOtheme %s but the theme now runs %s.',
                (string) ($compiled['compiled_version'] ?? 'unknown'),
                (string) ($compiled['theme_version'] ?? 'unknown')
            );
        }

        if (($childTheme['present'] ?? false) !== true) {
            $warnings[] = 'No child theme is active. Custom styles and portable brand Less have nowhere version-controllable to live, and would not survive a theme update.';
        }

        return $warnings;
    }
}
