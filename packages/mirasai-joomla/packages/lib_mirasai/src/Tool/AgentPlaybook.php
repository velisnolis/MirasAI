<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

/**
 * Job-to-channel routing for agents that just installed MirasAI.
 *
 * This is the first-call map: which tools to use for each job given only this
 * host, this host plus SSH, or this host plus mcp2cli / the local router.
 * Keep it in the MCP payload, not only in git docs — production agents never
 * see the repository.
 */
class AgentPlaybook
{
    public const VERSION = 6;

    /**
     * Short initialize prefix. Agents often skip long instructions; the full
     * matrix lives on system/diagnose.playbook.
     */
    public static function initializeInstructions(): string
    {
        return implode("\n", [
            'MirasAI Joomla host. This HTTP endpoint does not compile YOOtheme LESS.',
            'Call system/diagnose first and follow playbook. Do not use Customizer, WP-CLI, or SQL for YOOtheme Style writes.',
            'Builder layouts: use template/element-* on this host with if_match, dry_run, then confirm_guarded_write.',
            'Style CSS: only compile when your tools/list includes mirasai/style-preview; then use mirasai/style-update on the local router. Its preview shows a raw Google Fonts @import; the save localizes it, so never infer a write result from a preview.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(): array
    {
        return [
            'version' => self::VERSION,
            'read_this_first' => 'Pick the route from the tools you can actually see. Do not invent a Customizer, SQL, or browser path when a listed tool already covers the job.',
            'how_to_detect_your_channel' => [
                'this_host' => 'initialize.serverInfo.name is MirasAI (not @miras/mirasai-mcp) and tools/list has no mirasai/style-preview.',
                'router' => 'initialize.serverInfo.name is @miras/mirasai-mcp, or tools/list includes mirasai/style-preview.',
                'mcp2cli' => 'Same as whichever URL or stdio command you passed. mcp2cli --transport streamable against this host URL is this_host.',
                'ssh' => 'A shell on the CMS server. Not an MCP channel. Does not compile LESS.',
            ],
            'compiler_on_this_endpoint' => false,
            'compiler_present_iff' => 'mirasai/style-preview or mirasai/style-update appears in YOUR current tools/list (usually via local @miras/mirasai-mcp). This diagnose payload cannot see that list.',
            'depends_on' => self::dependsOn(),
            'channels' => self::channels(),
            'jobs' => self::jobs(),
            'anti_loops' => self::antiLoops(),
        ];
    }

    /**
     * What has to be true before a channel can do the jobs below.
     *
     * @return array<string, mixed>
     */
    private static function dependsOn(): array
    {
        return [
            'host_http' => [
                'Monitor and Builder credentials limit tools/list and tools/call. For full access use authenticated MCP (Joomla API token, Super User gated). Anonymous 401 is missing auth, not a missing package.',
                'This package version actually deployed.',
            ],
            'router' => [
                'A local machine with Node.js 20+ and @miras/mirasai-mcp (Cloud Agents without 1Password/SSH cannot compile).',
                'sites.json entry for the target site_id. default_site_id may be a different site — always pass site_id.',
                'style_worker_sha256 pinned to THAT site\'s templates/yootheme/assets/admin/js/worker.js. Re-pin after a YOOtheme upgrade.',
                'Host credentials (op:// or env).',
            ],
            'ssh' => [
                'A working user key to the account, not a Host alias that forces root.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function channels(): array
    {
        return [
            'this_host' => [
                'use_for' => [
                    'site inspect',
                    'content read/translate',
                    'YOOtheme Builder layouts',
                    'Style read/diagnose',
                    'guarded Style write only when you already have compiled LTR/RTL CSS',
                ],
                'cannot' => [
                    'compile YOOtheme LESS',
                    'regenerate theme.<id>.css from config alone',
                    'reach the endpoint without a valid API token',
                ],
                'storage' => 'Style JSON lives in #__template_styles.params.config, not in Builder module JSON.',
            ],
            'router' => [
                'binary' => 'mirasai-mcp serve',
                'package' => '@miras/mirasai-mcp',
                'use_for' => [
                    'YOOtheme Style preview, compile, guarded write, verify',
                    'multi-site routing',
                    'everything this host can do, proxied',
                ],
                'cannot' => [
                    'compile if style_worker_sha256 is missing or mismatches worker.js',
                    'write the intended site if you omit site_id and default_site_id is elsewhere',
                ],
                'requires' => [
                    'Node.js 20+',
                    'sites.json entry with style_worker_sha256 pinned for this site_id',
                    'host credentials for that site',
                ],
            ],
            'mcp2cli' => [
                'use_for' => 'Whatever MCP it is pointed at. Pointed at this host: same as this_host. Pointed at mirasai-mcp serve (stdio): same as router.',
                'do_not_assume' => 'Having mcp2cli does not mean you have the Style compiler.',
                'cli_gotchas' => [
                    'The --dry-run flag is store_true. Omitting it still sends dry_run=true to the tool. A real write needs JSON with dry_run=false and confirm_guarded_write=true (typically --stdin).',
                    'Pass --site-id on every call; the router default_site_id may be another site.',
                    'With --stdin, also put site_id inside the JSON body. Upstream mcp2cli (up to 3.7.0) drops every flag, --site-id included, when --stdin is given, and the router then falls back to default_site_id without saying so.',
                ],
            ],
            'ssh' => [
                'use_for' => [
                    'backups',
                    'read the first line of templates/yootheme/css/theme.<id>.css (compiled on …)',
                    'purge page cache after a CSS write',
                ],
                'cannot' => [
                    'regenerate YOOtheme CSS',
                    'make style-read.stale_sources flip by editing template style params',
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function jobs(): array
    {
        return [
            [
                'id' => 'inspect_site',
                'do' => 'See what is installed and which tools exist.',
                'best' => 'system/diagnose (this payload) then system/info.',
                'avoid' => ['guessing missing addons from a 404'],
            ],
            [
                'id' => 'content',
                'do' => 'Read or translate articles/categories; publish or unpublish an article.',
                'best' => 'content/list, content/read, then content/translate with dry_run=true. Apply the identical request with dry_run=false, preview etag as if_match and confirm_guarded_write=true. New articles default to state=0; updates preserve alias/state. Select target_id for an unassociated target and create_menu or menu_id for menu changes. Inspect status=partial and keep returned IDs before any retry. MirasAI does not auto-translate. For Builder articles, use yootheme_translatable_nodes[].replacement_key.',
                'article_state' => 'content/update publishes (state 1) or unpublishes (state 0) an existing article, and nothing else. if_match is the etag of content/read. It refuses an article that is open for editing and a site with workflows enabled, and lists the menu items that point to the article without changing them. Smart Search is not told: its index keeps the old state until it is rebuilt.',
                'menu' => 'menu/item-list returns the tree etag. Use menu/item-save for draft article or URL links, publication, titles, URL targets, sibling order or complete language groups. Return preview_token with if_match and confirm_guarded_write. An empty peer list detaches only the selected item.',
                'fields' => 'Use fields/list with article_id to discover keys. Only writable fields accept fields/update with the ETag and preview_token.',
                'media' => 'On the local router use mirasai/media-upload with site_id, dedicated media_root and native Joomla API token. Confirm the exact manifest.',
                'not_covered' => 'Trash, archive, article alias and category require the Joomla administrator or its Web Services API.',
                'ssh' => 'Unnecessary unless debugging language associations outside MCP.',
            ],
            [
                'id' => 'yootheme_builder',
                'do' => 'Change Builder elements, props, sources, templates, modules.',
                'best' => 'template/list → template/element-read → template/element-schema if needed → template/element-* with if_match, dry_run, confirm_guarded_write. Send the dry run\'s preview_token back with the confirm: a confirm with other arguments is then refused (preview_mismatch). The token is a hash of the tool and its arguments, not a session: it does not expire, and two identical dry runs give the same one. That the preview is still current comes from if_match. Use template/element-transfer between layouts with two ETags and preview_token. On partial_move inspect both targets before retrying. already_applied acknowledges a confirmed write without repeating it. To find the element type for a need ("faq", "carousel"), template/element-types with search (YOOtheme 5.1 or later). From 5.1, a write that puts an element where the Builder does not take it is refused with invalid_placement; allowed_parents says where it goes.',
                'new_template' => 'template/create with the collection_etag of template/list: it is created switched off. Fill it with template/element-add and check it with template/render-check and a context_id. Switching it on changes what visitors see: template/set-status (and template/move for the order) with a dry run first; shadowed_by in the preview means an earlier template hides it. Then site/public-fetch on a page of that type.',
                'new_article' => 'An article created outside the Builder has no layout, and template/element-* answer article_layout_missing. template/layout-init with the etag of content/read writes the empty layout, only on an article with no text; then template/element-add with article_id and parent_path root.',
                'several_changes' => 'Several changes to one layout go in one call: template/element-batch applies operations in order under one if_match, all or nothing, and template/element-replace-children swaps every child of an element (path root rebuilds the page) instead of deleting and adding one by one. Every write answers new_etag, which is the if_match of the next write: do not re-read the layout between writes. Independent calls, such as reading several layouts, go in one mirasai/batch on the router.',
                'paths' => 'Copy paths from template/element-list or template/read mode=outline. The number is the position among all the children of the parent, not among those of the same type: text[2] is the third child, whatever the first two are. A path that does not resolve answers resolved_path, available_children and, when it can tell, did_you_mean: check that suggestion before writing with it.',
                'fallback_content' => 'A write to the article answers fallback_content. regenerated: the plain HTML in introtext, which Joomla search reads, matches the layout again. stale: YOOtheme could not render it here and it keeps the old text until the article is saved once in the Builder; visitors are not affected either way.',
                'undo' => 'Every element write and template/translate overwrite saves the layout it replaces first and answers its snapshot_id. To undo: template/snapshot-list for the target, then template/snapshot-restore with that snapshot_id, its restore_etag as if_match, a dry run first. Read later_snapshots and warnings before confirming: restoring an older snapshot also drops the writes made after it. An article gets its introtext back as it was. Snapshots last 30 days, 20 per target. A write that answers snapshot_failed did not happen.',
                'open_builder' => 'MirasAI writes the saved layout; the Builder edits a copy in the browser. If someone has the same article, template or module open in the Builder, ask them to save and close it before you write, or to reload it after. To change the layout they have open while they watch, YOOtheme\'s own MCP works inside the editor (system/info yootheme.mcp_supported, plus their YOOtheme account); it does not save, they do. See builder_save_drops_write.',
                'what_changed' => 'template/read with a key, since and an etag you had answers what changed in that template since then, element by element, instead of the whole layout (templates only; articles and modules have no since): to check your writes, or after stale_etag to see what someone else changed. It works from the etag right before a MirasAI write or restore, kept as a snapshot, or the current one; after a save in the Builder it gives the full read with since.found false.',
                'not_the_same_as' => 'YOOtheme Style / theme.css. Builder JSON does not go through less.js.',
                'avoid' => ['SQL on #__content fulltext', 'editing layout JSON on disk', 'Customizer'],
            ],
            [
                'id' => 'verify_visitor_view',
                'do' => 'After a Builder or content write, confirm what an anonymous visitor gets.',
                'best' => 'site/public-fetch with the page URL and expect=[the texts you changed]. Missing with cache_bust=false but found with cache_bust=true: a page cache serves an old copy, see purge_page_cache. Missing both ways: the write did not reach this URL, or the article is not published or not public (look at status and redirects).',
                'caveat' => 'It reads the served HTML only: text hidden with CSS still counts and content added by JavaScript is not seen. A draft answers 404 to visitors; that is expected. template/render-check cannot reproduce an archive, search or taxonomy request (warning listing_not_reproducible): for those templates this URL check is the proof.',
                'avoid' => ['treating a new etag as proof that visitors see the change'],
            ],
            [
                'id' => 'yootheme_style_read',
                'do' => 'Inspect Style variables, custom Less, compiled CSS freshness.',
                'best' => 'template/style-read. Optional template/style-sources for the import tree.',
                'caveat' => 'compiled.stale_sources is a Less-file mtime heuristic. It stays false after config-only edits (#__template_styles.params.config less/custom_less). compiled.stale_config is not detected on this host.',
                'ssh' => 'Optional: head -n1 templates/yootheme/css/theme.<id>.css',
            ],
            [
                'id' => 'yootheme_style_write',
                'do' => 'Change Style variables or custom Less and regenerate the served CSS.',
                'best_if_router_tools_listed' => 'mirasai/style-update: dry_run=true, review, then dry_run=false + confirm_guarded_write=true + fresh if_match. Empty vars recompiles the current config. Pass site_id. Use --stdin JSON so dry_run is not left at the CLI default.',
                'if_only_this_host' => 'STOP. template/style-update requires compiled_css and compiled_rtl you cannot produce here. Do not write template style params via SQL. Do not open the Customizer as the default path.',
                'proof' => 'New etag + CSS /* compiled on */ header moved. #fff vs #FFFFFF (and similar hex minify) may leave CSS bytes unchanged; that is not a failed write.',
                'last_resort_browser' => 'Only when the router is unavailable: Customizer, wait for iframe, change a real control and undo (this starts less.js), then await save(), then check the CSS compiled-on header. save() with dirty=false writes nothing.',
                'avoid' => [
                    'save() without a real control change',
                    'change() expecting a compile',
                    'SQL updates of #__template_styles.params',
                    'calling host template/style-update without router-compiled CSS hashes',
                ],
            ],
            [
                'id' => 'verify_css_on_disk',
                'do' => 'Prove the stylesheet actually changed.',
                'best_if_router_tools_listed' => 'mirasai/style-verify, then template/style-read. Treat fresh=true with caution: it is not a byte comparison and ignores config-only staleness.',
                'ssh' => 'Read the first line: /* YOOtheme Pro v… compiled on <ISO8601> */. Count tokens with grep -o, never grep -c. Decimals minify (-0.03em → -.03em).',
            ],
            [
                'id' => 'purge_page_cache',
                'do' => 'After a Style CSS write, or when site/public-fetch shows an old copy, drop HTML caches.',
                'best' => 'site/cache-purge: empties every Joomla cache group, core page cache included, and the pages of MAx Cache for Joomla. Every write of these tools already purges MAx Cache: read maxcache.state in its reply, and if it is failed, visitors may still get the old page. Page caches of other extensions (JCH Optimize) are listed under unsupported and need their own purge. A CDN in front is not purged. Then site/public-fetch to confirm.',
                'avoid' => ['assuming a params write refreshed the frontend CSS'],
            ],
            [
                'id' => 'files_db_sandbox',
                'do' => 'Read files, schema, or run constrained SQL/PHP.',
                'best' => 'file/read, file/list, db/schema, db/query. file/write and sandbox/execute-php need staging or production elevation.',
                'ssh' => 'Fine for backups. Do not use it as a Style compiler.',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private static function antiLoops(): array
    {
        return [
            [
                'id' => 'style_preview_import_not_final',
                'symptom' => 'The preview CSS has @import url(fonts.googleapis.com) and zero @font-face, so you conclude that applying it would make the site load fonts from Google and you refuse to write.',
                'cause' => 'Font localization is part of the save, not of the compile. StyleController::save() in YOOtheme and prepareCompiledCss() in MirasAI both call StyleFontLoader::parse() and css() and replace the @import with the @font-face blocks before writing the file.',
                'fix' => 'Apply it. mirasai/style-update localizes exactly like a Customizer save. Verify by counting @font-face and fonts.googleapis in the SERVED css, never in the preview. The stored file is larger than the compiled bytes the preview reports; that difference is the fonts.',
            ],
            [
                'id' => 'customizer_stale_less_in_open_tab',
                'symptom' => 'You edit a .less file on disk, save in the Customizer, and the CSS is identical except for the compiled-on header. Saving again changes nothing.',
                'cause' => 'The Customizer read the Less into browser memory when the tab was opened. Saving recompiles from that copy, not from disk. This is not a server or CDN cache: the file on disk is already correct.',
                'fix' => 'Reload the tab before saving. To tell this apart from a real compile problem in two minutes, compile the same thing with mirasai/style-preview, which reads from disk: if the router gives the new value and the Customizer the old one, the browser is the stale party. Same class as builder_save_drops_write.',
            ],
            [
                'id' => 'builder_save_drops_write',
                'symptom' => 'A write answered new_etag and the page showed it, and later the change is gone. Or the person says the Builder asked about a newer version when they saved.',
                'cause' => 'The Builder was open on that layout and the person saved it. The Builder saves the copy it loaded in the browser, not what is in the database. On an article it compares the article text first and asks; choosing to overwrite drops your write. On a template or module it never asks: the save replaces the layout without a word. MirasAI cannot see an open Builder tab.',
                'fix' => 'Before writing again, check that your change is gone: for a template, template/read with since and the etag_before of your write\'s snapshot (template/snapshot-list) lists what changed since then; for an article or module, template/element-read the element you wrote. If your change is not there, it was lost. When changes is truncated it may leave yours out, and with since.found false there is no list: then check the element itself with template/element-read. matches_current_state false in template/snapshot-list alone does not say so: a change to a template\'s name, conditions or status also gives it. Once the Builder is closed or reloaded, redo only what is missing, with the new etag. Restoring snapshots does not bring it back: they keep the layout from before each MirasAI write, not the result of yours.',
            ],
            [
                'id' => 'row_layout_whole_in_builder',
                'symptom' => 'Columns written with template/element-add or element-update-props show at the right widths on the page, but the Builder shows the row as «Whole», draws the columns wrong and «Edit layout» says it will reset the widths.',
                'cause' => 'The page takes the widths from each column (width_medium, width_small…). The Builder row panel reads the row prop layout, the column widths joined by commas, with «|» before the width_small set: 3-4,1-4 or 1-4,1-4,1-4,1-4|1-2,1-2,1-2,1-2. render-check and public-fetch cannot see it.',
                'fix' => 'Set layout in the same write as the widths. template/element-add fills it for a new row whose widths match a Builder layout (row_layout_filled). element-update-props warns with row_layout_mismatch and the layout to set; template/audit finds old ones.',
            ],
            [
                'id' => 'customizer_save_noop',
                'symptom' => 'Customizer save() returns success; CSS compiled-on header unchanged.',
                'cause' => 'dirty was false. save() is a silent no-op. change() only marks dirty and does not start less.js.',
                'fix' => 'Use mirasai/style-update when available. Otherwise touch a real control, undo, then save(), then check the CSS header.',
            ],
            [
                'id' => 'sql_style_config',
                'symptom' => 'template style params have new less vars; frontend still serves old CSS.',
                'cause' => 'YOOtheme Pro 5 has no server-side compiler. Frontend never rebuilds CSS.',
                'fix' => 'Do not write Style config via SQL. Use mirasai/style-update so config and CSS stay in lockstep.',
            ],
            [
                'id' => 'host_style_update_missing_css',
                'symptom' => 'template/style-update errors on compiled_css or hash mismatch.',
                'cause' => 'You are on the host. Compilation lives in the local router.',
                'fix' => 'Switch mcp2cli/client to mirasai-mcp serve, or stop. Do not fall through to the Customizer by default.',
            ],
            [
                'id' => 'stale_sources_false_negative',
                'symptom' => 'style-read reports stale_sources=false after a config-only change.',
                'cause' => 'The heuristic compares CSS mtime with Less files, not with stored config.',
                'fix' => 'Ignore stale_sources for config-only edits. Recompile via the router, or treat CSS as stale until the compiled-on header moves.',
            ],
            [
                'id' => 'mcp2cli_host_is_not_router',
                'symptom' => 'mcp2cli --list shows template/style-update but not mirasai/style-preview.',
                'cause' => 'mcp2cli is pointed at the CMS HTTP endpoint.',
                'fix' => 'Keep that for Builder/content. For Style compile, point mcp2cli at `mirasai-mcp serve` (stdio) with a pinned style_worker_sha256.',
            ],
            [
                'id' => 'router_wrong_site_or_unpinned_worker',
                'symptom' => 'Compile hits the wrong site, style_worker_hash_required, or hash_mismatch.',
                'cause' => 'default_site_id is another site, or worker.js changed after a YOOtheme upgrade and the pin did not.',
                'fix' => 'Pass site_id every call. Re-pin style_worker_sha256 to the live worker.js after reviewing the hash.',
            ],
            [
                'id' => 'mcp2cli_dry_run_omitted',
                'symptom' => 'style-update reports ok but dry_run=true; nothing written.',
                'cause' => 'mcp2cli --dry-run is store_true and the tool defaults dry_run to true when the field is omitted.',
                'fix' => 'Send JSON with dry_run=false and confirm_guarded_write=true via --stdin. Do not confirm twice without a fresh etag.',
            ],
            [
                'id' => 'hex_minify_same_css_bytes',
                'symptom' => 'Config shows #fff instead of #FFFFFF but CSS sha256/bytes look unchanged.',
                'cause' => 'Less minifies equivalent hex. A recompile can also rewrite the compiled-on header without a visible colour change.',
                'fix' => 'Prove the write with style-read and the CSS compiled-on header, not a screenshot.',
            ],
            [
                'id' => 'unauthenticated_host',
                'symptom' => 'Host MCP returns 401. Agent assumes MirasAI is not installed.',
                'cause' => 'Anonymous REST is rejected. The Joomla API token was not sent.',
                'fix' => 'Call with a Super User API token.',
            ],
        ];
    }
}
