#!/usr/bin/env bash
# Phase 4 integration tests for theme/extract-to-modules
# Requires: Docker lab running (bootstrap-lab.sh), jq installed
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MCP_TOKEN_FILE="${ROOT_DIR}/.docker-build/mcp-token.txt"

PASS=0
FAIL=0
SKIP=0

# ── Helpers ──────────────────────────────────────────────────────────────────

load_env() {
  if [[ ! -f "${ROOT_DIR}/.env" ]]; then
    echo "Missing ${ROOT_DIR}/.env" >&2
    exit 1
  fi
  set -a
  # shellcheck disable=SC1091
  source "${ROOT_DIR}/.env"
  set +a
}

require_cmd() {
  if ! command -v "$1" >/dev/null 2>&1; then
    echo "Missing required command: $1" >&2
    exit 1
  fi
}

mcp_token() {
  cat "$MCP_TOKEN_FILE"
}

# __LANGS__ in the arguments stands for every published content language (LANGS_JSON): replacing a theme area
# must cover them all. Modules the tool reports as created are recorded, so cleanup removes only this run's.
mcp_call() {
  local tool_name="$1"
  local args_json="${2//__LANGS__/${LANGS_JSON}}"
  local response

  response="$(curl -fsS -X POST "http://127.0.0.1:${JOOMLA_HTTP_PORT}/api/v1/mirasai/mcp" \
    -H 'Content-Type: application/json' \
    -H "X-Joomla-Token: $(mcp_token)" \
    -d "$(printf '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"%s","arguments":%s},"id":1}' "$tool_name" "$args_json")")"

  printf '%s' "$response" | jq -r '.result.content[0].text // empty' 2>/dev/null \
    | jq -r '.modules[]? | select(.action == "created") | .module_id // empty' 2>/dev/null \
    >> "$RUN_MODULES_FILE" || true
  printf '%s' "$response"
}

db_exec() {
  docker compose exec -T db sh -eu -c \
    "mysql -N -u\"${MYSQL_USER}\" -p\"${MYSQL_PASSWORD}\" \"${MYSQL_DATABASE}\" -e \"$1\""
}

# Extract the tool result content from MCP JSON-RPC response.
# tools/call returns: { result: { content: [{ type: "text", text: "<json>" }] } }
extract_result() {
  local response="$1"
  printf '%s' "$response" | jq -r '.result.content[0].text // empty' 2>/dev/null \
    || printf '%s' "$response"
}

assert_json_field() {
  local json="$1"
  local path="$2"
  local expected="$3"
  local actual

  actual="$(printf '%s' "$json" | jq -r "$path" 2>/dev/null)"

  if [[ "$actual" == "$expected" ]]; then
    return 0
  fi

  echo "  ASSERT FAILED: $path expected '$expected' got '$actual'" >&2
  return 1
}

assert_json_field_not() {
  local json="$1"
  local path="$2"
  local unexpected="$3"
  local actual

  actual="$(printf '%s' "$json" | jq -r "$path" 2>/dev/null)"

  if [[ "$actual" != "$unexpected" ]]; then
    return 0
  fi

  echo "  ASSERT FAILED: $path should not be '$unexpected'" >&2
  return 1
}

assert_json_numeric_gte() {
  local json="$1"
  local path="$2"
  local min="$3"
  local actual

  actual="$(printf '%s' "$json" | jq -r "$path" 2>/dev/null)"

  if [[ "$actual" -ge "$min" ]] 2>/dev/null; then
    return 0
  fi

  echo "  ASSERT FAILED: $path expected >= $min got '$actual'" >&2
  return 1
}

run_test() {
  local name="$1"
  shift

  echo "── TEST: ${name}"

  if "$@"; then
    PASS=$((PASS + 1))
    echo "   ✓ PASS"
  else
    FAIL=$((FAIL + 1))
    echo "   ✗ FAIL"
  fi
}

skip_test() {
  local name="$1"
  local reason="$2"
  SKIP=$((SKIP + 1))
  echo "── TEST: ${name}"
  echo "   ⊘ SKIP: ${reason}"
}

# ── Fixtures ─────────────────────────────────────────────────────────────────

# Set in main(), once load_env has read .env.
PREFIX=""
LANGS_JSON="[]"
# Ids this run created: modules (one per line) and template styles. Cleanup touches nothing else.
RUN_MODULES_FILE=""
RUN_STYLE_IDS=""
ORIGINAL_STYLE_ID=""
# 'NULL', or 'x' followed by the hex of the params, so that empty params are not mistaken for a missing copy.
ORIGINAL_PARAMS=""
# The language filter plugin's enabled value before the run (0 or 1); tests 1-7 need it on.
ORIGINAL_FILTER=""

ensure_languages() {
  # Make sure ca-ES and es-ES content languages exist.
  # Joomla ships with en-GB by default; we add ca-ES and es-ES if missing.
  for lang_tag in ca-ES es-ES; do
    local exists
    exists="$(db_exec "SELECT COUNT(*) FROM ${PREFIX}languages WHERE lang_code='${lang_tag}';")"
    if [[ "${exists// /}" == "0" ]]; then
      local title
      case "$lang_tag" in
        ca-ES) title="Català" ;;
        es-ES) title="Español" ;;
      esac
      db_exec "INSERT INTO ${PREFIX}languages (lang_code, title, title_native, sef, image, description, metakey, metadesc, sitename, published, access, ordering) VALUES ('${lang_tag}', '${title}', '${title}', '${lang_tag%%\-*}', '${lang_tag%%\-*}', '', '', '', '', 1, 1, 0);"
    fi
  done
}

get_active_style_id() {
  local result
  result="$(db_exec "SELECT id FROM ${PREFIX}template_styles WHERE template='yootheme' AND client_id=0 AND home=1 LIMIT 1;")"
  echo "${result// /}"
}

inject_footer_area() {
  local style_id="$1"

  # Read current params, inject a minimal footer area if not present.
  # We do this via a PHP one-liner inside the Joomla container for safe JSON manipulation.
  docker compose exec -T joomla php -r "
    \$db = include '/var/www/html/libraries/vendor/autoload.php';
    require '/var/www/html/configuration.php';
    \$c = new \JConfig;
    \$pdo = new PDO('mysql:host=db;dbname=' . \$c->db, \$c->user, \$c->password);
    \$row = \$pdo->query('SELECT params FROM ${PREFIX}template_styles WHERE id=${style_id}')->fetch();
    \$params = json_decode(\$row['params'], true) ?: [];
    \$config = isset(\$params['config']) ? json_decode(\$params['config'], true) : [];
    if (!isset(\$config['footer']['content'])) {
      \$config['footer'] = ['content' => [
        'type' => 'layout',
        'children' => [[
          'type' => 'section',
          'props' => ['style' => 'default'],
          'children' => [[
            'type' => 'row',
            'children' => [[
              'type' => 'column',
              'children' => [[
                'type' => 'text',
                'props' => ['content' => '© 2026 Test Site', 'title' => 'Footer Title'],
              ]],
            ]],
          ]],
        ]],
      ]];
      \$params['config'] = json_encode(\$config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      \$stmt = \$pdo->prepare('UPDATE ${PREFIX}template_styles SET params = ? WHERE id = ?');
      \$stmt->execute([json_encode(\$params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ${style_id}]);
      echo 'injected';
    } else {
      echo 'exists';
    }
  "
}

run_module_ids() {
  sort -un "$RUN_MODULES_FILE" | grep -E '^[0-9]+$' | paste -sd, - || true
}

cleanup_test_modules() {
  local ids
  ids="$(run_module_ids)"

  if [[ -n "$ids" ]]; then
    db_exec "DELETE FROM ${PREFIX}modules_menu WHERE moduleid IN (${ids});" \
      && db_exec "DELETE FROM ${PREFIX}modules WHERE id IN (${ids});" \
      && : > "$RUN_MODULES_FILE"
  fi
}

# Puts the style's params back first, then removes what the run created. Fails the run if either fails.
restore_original_state() {
  local status=$?
  local params_restored=true

  if [[ -n "$ORIGINAL_STYLE_ID" && -n "$ORIGINAL_PARAMS" ]]; then
    local value="NULL"
    [[ "$ORIGINAL_PARAMS" == "NULL" ]] || value="UNHEX('${ORIGINAL_PARAMS#x}')"

    if ! db_exec "UPDATE ${PREFIX}template_styles SET params = ${value} WHERE id = ${ORIGINAL_STYLE_ID};"; then
      echo "Could not restore the params of template style ${ORIGINAL_STYLE_ID}." >&2
      status=1
      params_restored=false
    fi
  fi

  if [[ -n "$RUN_STYLE_IDS" ]] && ! db_exec "DELETE FROM ${PREFIX}template_styles WHERE id IN (${RUN_STYLE_IDS#,});"; then
    echo "Could not remove the template styles this run created: ${RUN_STYLE_IDS#,}." >&2
    status=1
  fi

  # The style may still point its area at the run's module position: then the modules are all that shows it, and
  # the language filter stays on so they do not all show together.
  if [[ -n "$RUN_MODULES_FILE" ]] && ! $params_restored; then
    echo "Kept the modules this run created, as the style was not restored: $(run_module_ids)." >&2
    [[ "$ORIGINAL_FILTER" == "0" ]] && echo "Left the language filter plugin enabled; it was disabled before the run." >&2
  elif [[ -n "$RUN_MODULES_FILE" ]]; then
    if ! cleanup_test_modules; then
      echo "Could not remove the modules this run created: $(run_module_ids)." >&2
      status=1
    fi

    rm -f "$RUN_MODULES_FILE"
  fi

  if $params_restored && [[ -n "$ORIGINAL_FILTER" ]] && ! set_language_filter "$ORIGINAL_FILTER"; then
    echo "Could not set the language filter plugin back to enabled=${ORIGINAL_FILTER}." >&2
    status=1
  fi

  exit "$status"
}

set_language_filter() {
  db_exec "UPDATE ${PREFIX}extensions SET enabled = ${1} WHERE type = 'plugin' AND folder = 'system' AND element = 'languagefilter';"
}

max_module_id() {
  db_exec "SELECT COALESCE(MAX(id), 0) FROM ${PREFIX}modules;"
}

restore_footer_area() {
  local style_id="$1"
  docker compose exec -T joomla php -r "
    require '/var/www/html/configuration.php';
    \$c = new \JConfig;
    \$pdo = new PDO('mysql:host=db;dbname=' . \$c->db, \$c->user, \$c->password);
    \$row = \$pdo->query('SELECT params FROM ${PREFIX}template_styles WHERE id=${style_id}')->fetch();
    \$params = json_decode(\$row['params'], true) ?: [];
    \$config = isset(\$params['config']) ? json_decode(\$params['config'], true) : [];
    \$config['footer'] = ['content' => [
      'type' => 'layout',
      'children' => [[
        'type' => 'section',
        'props' => ['style' => 'default'],
        'children' => [[
          'type' => 'row',
          'children' => [[
            'type' => 'column',
            'children' => [[
              'type' => 'text',
              'props' => ['content' => '© 2026 Test Site', 'title' => 'Footer Title'],
            ]],
          ]],
        ]],
      ]],
    ]];
    unset(\$params['mirasai_backups']);
    \$params['config'] = json_encode(\$config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    \$stmt = \$pdo->prepare('UPDATE ${PREFIX}template_styles SET params = ? WHERE id = ?');
    \$stmt->execute([json_encode(\$params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ${style_id}]);
  "
}

insert_preexisting_module() {
  local position="$1"
  local lang="$2"

  db_exec "INSERT INTO ${PREFIX}modules (title, note, content, ordering, position, published, module, access, showtitle, params, client_id, language) VALUES ('Test Preexisting Footer', 'manual', 'Some content', 0, '${position}', 1, 'mod_custom', 1, 0, '{}', 0, '${lang}'); SELECT LAST_INSERT_ID();" >> "$RUN_MODULES_FILE"
}

# ── Test Cases ───────────────────────────────────────────────────────────────

test_1_single_style_normal() {
  # Test 1: Single YOOtheme style — normal extraction
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__,
    "translations": {
      "es-ES": {
        "root>section[0]>row[0]>column[0]>text[0].content": "© 2026 Sitio de prueba",
        "root>section[0]>row[0]>column[0]>text[0].title": "Pie de página"
      }
    }
  }')"

  result="$(extract_result "$response")"

  assert_json_field "$result" '.area' 'footer' \
    && assert_json_field "$result" '.template_style_id' "$style_id" \
    && assert_json_field "$result" '.dry_run' 'false' \
    && assert_json_numeric_gte "$result" '.modules_created' 2 \
    && assert_json_field "$result" '.theme_area.status' 'replaced' \
    && assert_json_field_not "$result" '.theme_area.backup_reference' 'null' \
    && assert_theme_area_backup_saved "$style_id"
}

# restore_footer_area() removes earlier backups, so exactly one must survive the run.
assert_theme_area_backup_saved() {
  local style_id="$1" count
  count="$(db_exec "SELECT JSON_LENGTH(params, '\$.mirasai_backups.theme_areas') FROM ${PREFIX}template_styles WHERE id = ${style_id};")"
  count="${count// /}"
  if [[ "$count" != "1" ]]; then
    echo "  Expected 1 saved theme-area backup in template style ${style_id}, found: ${count:-none}"
    return 1
  fi
}

test_2_multiple_styles() {
  # Test 2: Multiple template_styles — ensure explicit style_id works
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  # Create a second (non-home) YOOtheme style
  local clone_id
  clone_id="$(db_exec "INSERT INTO ${PREFIX}template_styles (template, client_id, home, title, params) VALUES ('yootheme', 0, 0, 'YOOtheme Test Clone', '{}'); SELECT LAST_INSERT_ID();")"
  clone_id="${clone_id// /}"
  RUN_STYLE_IDS="${RUN_STYLE_IDS},${clone_id}"

  # Call with explicit template_style_id pointing to the active one
  local response result
  response="$(mcp_call 'theme/extract-to-modules' "{
    \"area\": \"footer\", \"confirm_guarded_write\": true,
    \"languages\": __LANGS__,
    \"template_style_id\": ${style_id}
  }")"

  result="$(extract_result "$response")"

  local ok=true
  assert_json_field "$result" '.template_style_id' "$style_id" || ok=false

  # Call without explicit id — should resolve to the active style, not the clone
  cleanup_test_modules
  restore_footer_area "$style_id"

  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }')"

  result="$(extract_result "$response")"
  assert_json_field "$result" '.template_style_id' "$style_id" || ok=false

  # Call targeting the clone — should fail (no footer area)
  response="$(mcp_call 'theme/extract-to-modules' "{
    \"area\": \"footer\", \"confirm_guarded_write\": true,
    \"languages\": __LANGS__,
    \"template_style_id\": ${clone_id}
  }" 2>&1)" || true

  result="$(extract_result "$response")"
  # Either error in result or empty (no footer)
  local has_error
  has_error="$(printf '%s' "$result" | jq -r '.error // empty' 2>/dev/null)"
  [[ -n "$has_error" ]] || ok=false

  # Cleanup clone
  db_exec "DELETE FROM ${PREFIX}template_styles WHERE id=${clone_id};" && RUN_STYLE_IDS="${RUN_STYLE_IDS/,${clone_id}/}"

  $ok
}

test_3_preexisting_module_conflict() {
  # Test 3: Non-MirasAI module at same position — should error without force
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  # Insert a non-MirasAI module at position "footer" for ca-ES
  insert_preexisting_module "footer" "ca-ES"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }' 2>&1)" || true

  result="$(extract_result "$response")"

  local has_error
  has_error="$(printf '%s' "$result" | jq -r '.error // empty' 2>/dev/null)"

  local has_conflicts
  has_conflicts="$(printf '%s' "$result" | jq -r '.conflicts | length // 0' 2>/dev/null)"

  [[ -n "$has_error" ]] && [[ "$has_conflicts" -ge 1 ]]
}

test_4_idempotent_rerun() {
  # Test 4: Re-run should reuse existing modules, not create new ones
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  # First run: creates modules
  mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }' >/dev/null

  # Second run: should reuse
  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }')"

  result="$(extract_result "$response")"

  assert_json_field "$result" '.modules_created' '0' \
    && assert_json_numeric_gte "$result" '.modules_reused' 2 \
    && assert_json_field "$result" '.theme_area.status' 'already_replaced'
}

test_5_dry_run() {
  # Test 5: dry_run should not create modules or replace theme area
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  # Count modules before
  local count_before
  count_before="$(db_exec "SELECT COUNT(*) FROM ${PREFIX}modules WHERE note LIKE 'mirasai:%';")"
  count_before="${count_before// /}"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer",
    "languages": __LANGS__,
    "dry_run": true
  }')"

  result="$(extract_result "$response")"

  # Count modules after — should be unchanged
  local count_after
  count_after="$(db_exec "SELECT COUNT(*) FROM ${PREFIX}modules WHERE note LIKE 'mirasai:%';")"
  count_after="${count_after// /}"

  assert_json_field "$result" '.dry_run' 'true' \
    && assert_json_field "$result" '.theme_area.status' 'would_replace' \
    && [[ "$count_before" == "$count_after" ]]
}

test_6_replace_theme_area_false() {
  # Test 6: replace_theme_area=false — creates modules but doesn't swap theme area
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": ["ca-ES"],
    "replace_theme_area": false
  }')"

  result="$(extract_result "$response")"

  assert_json_numeric_gte "$result" '.modules_created' 1 \
    && assert_json_field "$result" '.theme_area.status' 'skipped'
}

test_7_partial_languages_refused() {
  # Test 7: replacing the area with modules for only some of the languages the style shows is refused
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  if [[ "$(printf '%s' "$LANGS_JSON" | jq 'length')" -lt 2 ]]; then
    echo "  Needs at least two published content languages"
    return 1
  fi

  cleanup_test_modules
  restore_footer_area "$style_id"

  # The tool requires the source language; a dry run over every language reports it.
  local language params_before params_after
  language="$(extract_result "$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "dry_run": true, "languages": __LANGS__
  }')" | jq -r '.source_language // empty')"
  [[ -n "$language" ]] || { echo "  The dry run did not report a source language"; return 1; }

  local max_before
  params_before="$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")"
  max_before="$(max_module_id)"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' "{
    \"area\": \"footer\", \"confirm_guarded_write\": true,
    \"languages\": [\"${language}\"]
  }")"

  result="$(extract_result "$response")"
  params_after="$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")"

  assert_json_field "$result" '.code' 'languages_not_covered' \
    && [[ -z "$(run_module_ids)" ]] \
    && [[ "$(max_module_id)" == "$max_before" ]] \
    && [[ "$params_before" == "$params_after" ]]
}

test_8_language_filter_disabled() {
  # Test 8: without the language filter, per-language modules would all show together; the call is refused
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  local max_before response result ok=true
  max_before="$(max_module_id)"
  set_language_filter 0 || return 1

  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }')"

  set_language_filter 1 || ok=false
  result="$(extract_result "$response")"

  assert_json_field "$result" '.code' 'language_filter_disabled' || ok=false
  [[ "$(max_module_id)" == "$max_before" ]] || ok=false
  $ok
}

test_9_hidden_module_refused() {
  # Test 9: an existing managed module that not every visitor sees cannot stand in for the theme area
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  local response result
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__,
    "replace_theme_area": false
  }')"
  result="$(extract_result "$response")"

  local hidden_id
  hidden_id="$(printf '%s' "$result" | jq -r '[.modules[] | select(.action == "created")][0].module_id // empty')"
  [[ -n "$hidden_id" ]] || { echo "  The setup extraction created no module"; return 1; }
  db_exec "UPDATE ${PREFIX}modules SET access = 2 WHERE id = ${hidden_id};"

  local params_before
  params_before="$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")"

  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }')"
  result="$(extract_result "$response")"

  assert_json_field "$result" '.code' 'module_not_visible' \
    && assert_json_field "$result" '.modules[0].module_id' "$hidden_id" \
    && [[ "$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")" == "$params_before" ]]
}

test_10_reused_module_content() {
  # Test 10: modules left by an earlier extraction stand in for the area only when they hold its content
  local style_id
  style_id="$(get_active_style_id)"
  [[ -n "$style_id" ]] || { echo "  No active YOOtheme style found"; return 1; }

  cleanup_test_modules
  restore_footer_area "$style_id"

  local response result ok=true
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__,
    "replace_theme_area": false
  }')"
  result="$(extract_result "$response")"

  local other_id
  other_id="$(printf '%s' "$result" | jq -r '[.modules[] | select(.action == "created")][0].module_id // empty')"
  [[ -n "$other_id" ]] || { echo "  The setup extraction created no module"; return 1; }

  # Same content: reused, and the area is replaced.
  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__,
    "dry_run": true
  }')"
  result="$(extract_result "$response")"
  assert_json_field "$result" '.theme_area.status' 'would_replace' || ok=false
  assert_json_field "$result" '[.modules[].action] | unique | join(",")' 'exists' || ok=false

  # Another style's footer with the same structure and other text, as its extraction would leave: refused.
  db_exec "UPDATE ${PREFIX}modules SET content = REPLACE(content, 'Test Site', 'Other studio') WHERE id = ${other_id} AND content LIKE '%Test Site%';"
  local params_before
  params_before="$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")"

  response="$(mcp_call 'theme/extract-to-modules' '{
    "area": "footer", "confirm_guarded_write": true,
    "languages": __LANGS__
  }')"
  result="$(extract_result "$response")"

  assert_json_field "$result" '.code' 'module_not_visible' || ok=false
  assert_json_field "$result" '.modules[0].module_id' "$other_id" || ok=false
  [[ "$(db_exec "SELECT MD5(params) FROM ${PREFIX}template_styles WHERE id = ${style_id};")" == "$params_before" ]] || ok=false
  $ok
}

# ── Main ─────────────────────────────────────────────────────────────────────

main() {
  require_cmd curl
  require_cmd jq
  require_cmd docker
  load_env
  PREFIX="${JOOMLA_DB_PREFIX}"

  if [[ ! -f "$MCP_TOKEN_FILE" ]]; then
    echo "Missing MCP token. Run docker/bootstrap-lab.sh first." >&2
    exit 1
  fi

  echo "Phase 4: ThemeExtractToModulesTool integration tests"
  echo "════════════════════════════════════════════════════"
  echo ""

  local style_id
  style_id="$(get_active_style_id)"

  if [[ -z "$style_id" ]]; then
    echo "No active YOOtheme template style found. Is YOOtheme Pro installed?" >&2
    exit 1
  fi

  echo "Active template_style id: ${style_id}"
  echo ""

  RUN_MODULES_FILE="$(mktemp)"
  ORIGINAL_PARAMS="$(db_exec "SELECT IF(params IS NULL, 'NULL', CONCAT('x', HEX(params))) FROM ${PREFIX}template_styles WHERE id = ${style_id};")"
  ORIGINAL_PARAMS="${ORIGINAL_PARAMS// /}"

  if [[ -z "$ORIGINAL_PARAMS" ]]; then
    echo "Could not read the params of template style ${style_id}; nothing was changed." >&2
    exit 1
  fi

  ORIGINAL_STYLE_ID="$style_id"
  trap restore_original_state EXIT

  ORIGINAL_FILTER="$(db_exec "SELECT enabled FROM ${PREFIX}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'languagefilter';")"
  ORIGINAL_FILTER="${ORIGINAL_FILTER// /}"
  [[ "$ORIGINAL_FILTER" =~ ^[01]$ ]] || { echo "The language filter plugin was not found." >&2; ORIGINAL_FILTER=""; exit 1; }
  set_language_filter 1

  ensure_languages
  LANGS_JSON="$(db_exec "SELECT lang_code FROM ${PREFIX}languages WHERE published = 1 ORDER BY ordering, lang_id;" | jq -R . | jq -sc .)"
  echo "Published content languages: ${LANGS_JSON}"

  run_test "1. Single style — normal extraction"          test_1_single_style_normal
  run_test "2. Multiple styles — explicit style_id"       test_2_multiple_styles
  run_test "3. Pre-existing module — conflict detection"  test_3_preexisting_module_conflict
  run_test "4. Idempotent re-run — module reuse"          test_4_idempotent_rerun
  run_test "5. dry_run — no mutations"                    test_5_dry_run
  run_test "6. replace_theme_area=false — modules only"   test_6_replace_theme_area_false
  run_test "7. Partial languages — replacement refused"   test_7_partial_languages_refused
  run_test "8. Language filter off — refused"             test_8_language_filter_disabled
  run_test "9. Hidden existing module — refused"          test_9_hidden_module_refused
  run_test "10. Reused module content — checked"          test_10_reused_module_content

  # The EXIT trap removes this run's modules and puts the style's params back.

  echo ""
  echo "════════════════════════════════════════════════════"
  echo "Results: ${PASS} passed, ${FAIL} failed, ${SKIP} skipped"

  if [[ "$FAIL" -gt 0 ]]; then
    exit 1
  fi
}

main "$@"
