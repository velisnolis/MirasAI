<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

/** Optional site-local credentials. A missing or malformed digest never grants access. */
final class ToolAccess
{
    private const DIAGNOSTICS = ['system/info', 'system/diagnose', 'sandbox/status', 'elevation/status', 'template/audit'];
    private const BUILDER = [
        'template/list', 'template/read', 'template/element-list', 'template/element-read',
        'template/element-types', 'template/element-schema', 'template/element-update-props',
        'template/element-add', 'template/element-move', 'template/element-clone',
        'template/element-transfer', 'template/element-delete',
    ];

    public static function profile(string $token): ?string
    {
        if (strlen($token) < 32) {
            return null;
        }
        foreach (['monitor', 'builder'] as $profile) {
            $name = 'MIRASAI_' . strtoupper($profile) . '_TOKEN_SHA256';
            $digest = defined($name) ? constant($name) : getenv($name);
            if (is_string($digest) && hash_equals($digest, hash('sha256', $token))) {
                return $profile;
            }
        }

        return null;
    }

    public static function permits(string|ClientAccess $profile, string $tool): bool
    {
        if ($profile instanceof ClientAccess) {
            return $profile->permits($tool);
        }
        return match ($profile) {
            'monitor' => in_array($tool, self::DIAGNOSTICS, true),
            'builder' => in_array($tool, self::BUILDER, true) || in_array($tool, self::DIAGNOSTICS, true),
            default => false,
        };
    }
}
