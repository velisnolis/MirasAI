<?php
/**
 * Test: Joomla's source-language guess falls back to the site default language,
 * not to a hard-coded ca-ES, when no article carries a specific language.
 *
 * Run from the repo root:
 *   php docker/test-source-language.php
 */

declare(strict_types=1);

namespace Joomla\Database {
    interface DatabaseInterface
    {
    }
}

namespace Joomla\CMS\Component {
    final class ComponentHelper
    {
        /** @var array<string, mixed> */
        public static array $languages = [];

        /** @var list<string> */
        public static array $asked = [];

        public static function getParams(string $option): object
        {
            self::$asked[] = $option;

            return new class ($option === 'com_languages' ? self::$languages : []) {
                /** @param array<string, mixed> $data */
                public function __construct(private array $data)
                {
                }

                public function get(string $key, mixed $default = null): mixed
                {
                    return $this->data[$key] ?? $default;
                }
            };
        }
    }
}

namespace {
    $root = dirname(__DIR__);

    require_once $root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/ToolInterface.php';
    require_once $root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/AbstractTool.php';

    /** Answers the article-count query with whatever row the test sets. */
    final class FakeDb implements \Joomla\Database\DatabaseInterface
    {
        /** @var array<string, mixed>|null */
        public ?array $row = null;

        /** @var list<string> the builder calls of the last query, as "method(args)" */
        public array $calls = [];

        public function getQuery(bool $new = false): object
        {
            $this->calls = [];
            $db = $this;

            return new class ($db) {
                public function __construct(private FakeDb $db)
                {
                }

                public function __call(string $name, array $args): static
                {
                    $this->db->calls[] = $name . '(' . json_encode($args) . ')';

                    return $this;
                }
            };
        }

        public function quoteName(string $name): string
        {
            return $name;
        }

        public function quote(string $value): string
        {
            return "'" . $value . "'";
        }

        public function setQuery(object $query, int $offset = 0, int $limit = 0): static
        {
            return $this;
        }

        /** @return array<string, mixed>|null */
        public function loadAssoc(): ?array
        {
            return $this->row;
        }
    }

    $fails = 0;
    $count = 0;
    function check(bool $ok, string $name): void
    {
        global $fails, $count;
        $count++;
        if (!$ok) {
            $fails++;
            echo "FAIL: $name\n";
        }
    }

    $db = new FakeDb();
    $tool = new class extends \Mirasai\Library\Tool\AbstractTool {
        public function __construct()
        {
        }

        public function useDb(\Joomla\Database\DatabaseInterface $db): void
        {
            $this->db = $db;
        }

        public function guess(): string
        {
            return $this->detectLikelySourceLanguage();
        }

        public function getName(): string
        {
            return 'test/source-language';
        }

        public function getDescription(): string
        {
            return '';
        }

        public function getInputSchema(): array
        {
            return ['type' => 'object'];
        }

        public function handle(array $arguments): array
        {
            return [];
        }
    };
    $tool->useDb($db);

    // Articles with a specific language decide it.
    $db->row = ['language' => 'es-ES', 'cnt' => 3, 'first_id' => 1];
    \Joomla\CMS\Component\ComponentHelper::$languages = ['site' => 'en-GB'];
    check($tool->guess() === 'es-ES', 'the most common article language wins');
    $q = implode(' ', $db->calls);
    check(str_contains($q, 'from(["#__content"])') && str_contains($q, "language != '*'") && str_contains($q, 'state >= 0'), 'the guess counts published/unpublished articles with a specific language');
    check(\Joomla\CMS\Component\ComponentHelper::$asked === [], 'articles with a language do not consult the site default');

    // Every article is "*": use the site default, not ca-ES.
    $db->row = null;
    check($tool->guess() === 'en-GB', 'all-"*" site falls back to the site default (en-GB)');
    check(\Joomla\CMS\Component\ComponentHelper::$asked === ['com_languages'], 'the site default is read from com_languages');
    \Joomla\CMS\Component\ComponentHelper::$languages = ['site' => 'fr-FR'];
    check($tool->guess() === 'fr-FR', 'all-"*" site falls back to the site default (fr-FR)');

    // No site default stored: en-GB, Joomla's own default.
    \Joomla\CMS\Component\ComponentHelper::$languages = [];
    check($tool->guess() === 'en-GB', 'no site default stored falls back to en-GB');
    \Joomla\CMS\Component\ComponentHelper::$languages = ['site' => ''];
    check($tool->guess() === 'en-GB', 'empty site default falls back to en-GB');

    // The theme-extract tool uses the shared guess, not a copy with its own fallback.
    $extract = (string) file_get_contents($root . '/packages/mirasai-joomla/packages/plg_mirasai_yootheme/src/Tool/ThemeExtractToModulesTool.php');
    check(str_contains($extract, '$this->detectLikelySourceLanguage()'), 'theme/extract-to-modules uses the shared guess');
    check(!str_contains($extract, "'ca-ES'"), 'theme/extract-to-modules has no hard-coded ca-ES');
    $abstract = (string) file_get_contents($root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/AbstractTool.php');
    check(!str_contains($abstract, "'ca-ES'"), 'AbstractTool has no hard-coded ca-ES');

    echo $fails === 0 ? "OK: $count checks\n" : "$fails of $count checks failed\n";
    exit($fails === 0 ? 0 : 1);
}
