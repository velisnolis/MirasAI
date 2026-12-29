<?php

declare(strict_types=1);

namespace Mirasai\Library\Mcp;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Event\Event;

/**
 * Tells MAx Cache for Joomla that visitors may see something else now.
 *
 * MAx Cache stores the pages as HTML that Apache serves without PHP and that never expires. It
 * follows the events of Joomla's models, and most tools here write to the database without them.
 */
final class Maxcache
{
    /** MAx Cache 0.1.41 and later listen to it. */
    private const EVENT = 'onMaxcachePurgeAll';

    /**
     * site/cache-purge does its own purge. The file tools only write in media/mirasai/sandbox, which
     * Joomla does not load: a page that includes one of those files needs site/cache-purge.
     */
    private const NO_PAGES = ['site/cache-purge', 'file/write', 'file/edit', 'file/delete'];

    /** Errors of tools that had already started writing. */
    private const MAYBE_WRITTEN = [
        'write_failed', 'write_not_persisted', 'layout_write_unverified', 'partial_move', 'copy_verification_failed',
    ];

    /**
     * Did this call change what visitors may see? Drafts count too: MAx Cache does the same with its own
     * events. So does all PHP run by sandbox/execute-php, because nobody can tell what it changed: a
     * purge that was not needed costs one slower visit per page, a missing one leaves the old page.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result the tool's own result, before any profile filter
     */
    public static function pagesChanged(string $tool, string $riskLevel, array $arguments, array $result): bool
    {
        if ($riskLevel === 'read' || in_array($tool, self::NO_PAGES, true)
            || ($arguments['dry_run'] ?? null) === true || ($result['dry_run'] ?? null) === true
            || ($result['action'] ?? null) === 'preview'
        ) {
            return false;
        }

        // The batch succeeds even if every item fails.
        if ($tool === 'content/translate-batch' && is_array($result['results'] ?? null)) {
            return array_filter($result['results'], self::wrote(...)) !== [];
        }

        return self::wrote($result);
    }

    /** @param array<string, mixed> $result */
    private static function wrote(array $result): bool
    {
        if (isset($result['error'])) {
            return ($result['possibly_written'] ?? false) === true
                // content/translate: false when nothing was tried, null when it cannot tell.
                || (array_key_exists('write_performed', $result) && $result['write_performed'] !== false)
                || (is_array($result['rollback'] ?? null) && ($result['rollback']['restored'] ?? null) === false)
                || in_array($result['code'] ?? null, self::MAYBE_WRITTEN, true);
        }

        // The write whose reply was lost: its purge may have been lost too.
        if (!empty($result['already_applied'])) {
            return true;
        }

        return ($result['would_change'] ?? null) !== false
            && ($result['total_fixed'] ?? null) !== 0
            && !in_array($result['action'] ?? null, ['unchanged', 'already_exists'], true);
    }

    /** Whether MAx Cache is enabled and new enough to be asked for a purge. */
    public static function available(): bool
    {
        try {
            if (!PluginHelper::isEnabled('system', 'maxcache')) {
                return false;
            }

            // Already loaded, except in the standalone endpoint. Loading it again does nothing.
            PluginHelper::importPlugin('system', 'maxcache');

            return Factory::getApplication()->getDispatcher()->getListeners(self::EVENT) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Ask for the same purge as its administrator button. Call it after the last write of the request.
     *
     * @return array{state: string, files?: int, warning?: string, reason?: string}|null
     *         null without MAx Cache, or with a version that cannot be asked. The reason can hold a server path.
     */
    public static function purge(): ?array
    {
        if (!self::available()) {
            return null;
        }

        try {
            $event = new Event(self::EVENT, ['result' => null]);
            Factory::getApplication()->getDispatcher()->dispatch(self::EVENT, $event);
            $result = $event->getArgument('result');
        } catch (\Throwable $exception) {
            $result = ['error' => $exception->getMessage()];
        }

        $reason = is_array($result) ? ($result['error'] ?? $result['skipped'] ?? null) : 'no_result';

        if ($reason !== null) {
            return [
                'state' => 'failed',
                'warning' => 'MAx Cache could not delete its stored pages, so visitors may still get the version from before this change. '
                    . 'The change itself is not undone. Purge MAx Cache from the Joomla administrator, or run site/cache-purge.',
                'reason' => (string) $reason,
            ];
        }

        return ['state' => 'purged', 'files' => (int) ($result['files'] ?? 0)];
    }
}
