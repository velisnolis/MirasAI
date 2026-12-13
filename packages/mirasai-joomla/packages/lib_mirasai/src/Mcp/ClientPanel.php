<?php
declare(strict_types=1);

namespace Mirasai\Library\Mcp;

/** The CMS dashboard checks administrator privileges and CSRF before passing a submission here. */
final class ClientPanel
{
    private const LABELS = [
        'style/read'=>'Consultar colors globals',
        'style/propose'=>'Proposar colors amb aprovació interna obligatòria',
        'style/history'=>'Consultar propostes d’estil pròpies',
        'style/revert'=>'Proposar la reversió d’un estil',
        'seo/audit'=>'Auditoria SEO pública',
        'seo/performance'=>'Rendiment de Google',
        'seo/queries'=>'Consultes de cerca',
        'seo/inspect'=>'Indexació a Google',
        'seo/compare'=>'Comparació de períodes',
        'seo/opportunities'=>'Oportunitats SEO',
        'content/read'=>'Llegir contingut',
        'fields/list'=>'Consultar els camps seleccionats',
        'fields/update'=>'Modificar els camps seleccionats',
        'template/element-list'=>'Consultar el Builder',
        'template/element-update-props'=>'Editar text i titulars del Builder',
        'template/element-move'=>'Moure elements dins del mateix contingut',
        'content/update'=>'Publicar o retirar pàgines o articles compatibles',
    ];

    public static function submit(array $data): ?string
    {
        $id = filter_var($data['user_id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id) {
            throw new \InvalidArgumentException('Indica un ID d’usuari vàlid.');
        }
        $old = ClientStore::read($id);
        $action = $data['action'] ?? '';
        if ($action === 'revoke') {
            ClientStore::save($id, []);
            return null;
        }
        if (!ClientStore::user($id) || ($action === 'create' ? $old : !$old)) {
            throw new \InvalidArgumentException('Revisa el compte, l’estat de l’usuari i els accessos existents.');
        }
        if (!in_array($action, ['create','update','rotate'], true)) {
            throw new \InvalidArgumentException('Acció no vàlida.');
        }
        $policy = ['role'=>(string) ($data['role'] ?? ''), 'tools'=>(array) ($data['tools'] ?? [])];
        foreach (['ids','categories','exclude','fields'] as $name) {
            $values = preg_split('/[\s,]+/', (string) ($data[$name] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($values as $value) {
                if (!preg_match($name === 'fields' ? '/^[a-zA-Z0-9_-]+$/' : '/^[1-9][0-9]{0,14}$/', $value)) {
                    throw new \InvalidArgumentException('Identificadors no vàlids.');
                }
            }
            $policy[$name] = $name === 'fields' ? $values : array_map('intval', $values);
        }
        $mode = ($data['mode'] ?? '') !== '' ? $data['mode'] : ($policy['role'] === 'advanced' ? 'autonomous' : 'supervised');
        if (!in_array($mode, ['draft','supervised','autonomous'], true)) {
            throw new \InvalidArgumentException('Modalitat no vàlida.');
        }
        $policy['mode'] = $mode;
        $policy['style_vars'] = preg_split('/[\s,]+/', (string) ($data['style_vars'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $issued = ClientAccess::issue($id, $policy, $action === 'update' ? $old : []);
        ClientStore::save($id, $issued['policy']);
        return $issued['token'];
    }

    public static function render(string $csrf, ?array $data): void
    {
        $esc = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<style>
            .mirasai-access .access-fields {display:flex;flex-wrap:wrap;gap:12px;margin:12px 0}
            .mirasai-access .access-fields label {display:grid;gap:4px;max-width:100%}
            .mirasai-access .access-fields :is(input,select) {max-width:100%;margin:0}
            .mirasai-access fieldset label {display:flex;align-items:baseline;gap:8px;padding:5px 0;line-height:1.5}
            .mirasai-access fieldset input[type=checkbox] {flex:none;margin:0;align-self:flex-start}
            .mirasai-access button {scroll-margin-block:8rem}
            @media (max-width:600px) {
                .mirasai-access .access-fields label {width:100%}
                .mirasai-access .access-fields :is(input,select) {width:100%;min-height:40px}
                .mirasai-access fieldset label {min-height:32px}
            }
        </style>';
        echo '<section class="mirasai-access" style="margin:18px 0;padding:16px;background:var(--body-bg,#fff);border:1px solid #adb5bd;border-radius:6px"><details' . ($data !== null ? ' open' : '') . '><summary style="cursor:pointer;font-weight:600">Accessos i permisos de clients</summary>';
        $base = \Joomla\CMS\Uri\Uri::root();
        echo '<p>Per connectar un assistent amb OAuth, comparteix només aquesta URL amb el client.</p>';
        echo '<code>'.$esc(rtrim($base,'/').'/mirasai/mcp').'</code>';
        echo '<p>El client pot revisar i retirar els accessos a <a href="'.$esc(rtrim($base,'/').'/mirasai/oauth/connections').'">Assistents connectats</a>. Si canvies els permisos, haurà de tornar a autoritzar l’assistent.</p>';
        if ($data !== null) {
            try {
                $token = self::submit($data);
                echo '<p role="status">Canvi desat.</p>';
                if ($token) {
                    echo '<p>Copia ara la credencial. No es tornarà a mostrar.</p><code style="overflow-wrap:anywhere">' . $esc($token) . '</code>';
                }
            } catch (\InvalidArgumentException $e) {
                echo '<p role="alert">' . $esc($e->getMessage()) . '</p>';
            } catch (\Throwable $e) {
                echo '<p role="alert">No s’ha pogut desar. Revisa els permisos i la configuració.</p>';
            }
        }
        if (ClientStore::reviewer()) {
            echo '<details><summary>Revisions d’estil · darreres 100 propostes</summary><ul>';
            foreach (ClientStore::changes(null,null,true) as $raw) {
                $row = json_decode($raw,true);
                if (!is_array($row) || ($row['state'] ?? '')==='draft') continue;
                $url = rtrim($base,'/').'/mirasai/style?id='.rawurlencode($row['change_id']);
                $label = match ($row['state']) {
                    'submitted'=>'Pendent de revisió', 'published'=>'Publicada', 'publishing'=>'En curs', default=>'Cal revisar',
                };
                echo '<li><a href="'.$esc($url).'">'.$esc($label.' · #'.$row['author'].' · '.$row['created_at']).'</a></li>';
            }
            echo '</ul></details>';
        }
        echo '<p>Només s’apliquen les eines marcades i els permisos de l’usuari del web. Els canvis confirmats poden afectar contingut publicat.</p>';
        foreach (array_merge(ClientStore::ids(), [0]) as $id) {
            $p = $id ? ClientStore::read($id) : [];
            $user = $id ? ClientStore::user($id) : null;
            $name = $user->display_name ?? $user->name ?? 'Compte inactiu';
            echo '<details style="padding:10px 0;border-top:1px solid #adb5bd"><summary style="cursor:pointer">' .
                ($id ? $esc("#$id · $name · " . $p['role']) : 'Nou accés') . '</summary>';
            echo '<form method="post" autocomplete="off">' . $csrf;
            echo '<div class="access-fields"><label>ID d’usuari <input name="access[user_id]" type="number" min="1" required ' .
                ($id ? 'readonly value="' . (int) $id . '"' : '') . '></label> <label>Perfil <select name="access[role]">';
            foreach (['viewer'=>'Consulta','editor'=>'Editor','advanced'=>'Avançat'] as $role=>$label) {
                echo '<option value="' . $role . '"' . (($p['role'] ?? '') === $role ? ' selected' : '') . '>' . $label . '</option>';
            }
            echo '</select></label> <label>Publicació <select name="access[mode]">';
            foreach ([''=>'Per defecte del perfil','draft'=>'Només esborrany','supervised'=>'Aprovació interna','autonomous'=>'Confirmació del client'] as $mode=>$label) {
                echo '<option value="' . $mode . '"' . (($p['mode'] ?? '') === $mode ? ' selected' : '') . '>' . $label . '</option>';
            }
            echo '</select></label></div><fieldset><legend>Eines permeses</legend>';
            foreach (self::LABELS as $tool=>$label) {
                $min = in_array($tool, ClientAccess::ceiling('viewer'), true) ? 'Consulta' :
                    (in_array($tool, ClientAccess::ceiling('editor'), true) ? 'Editor' : 'Avançat');
                echo '<label><input type="checkbox" name="access[tools][]" value="' . $tool . '"' .
                    (in_array($tool, $p['tools'] ?? ['content/read'], true) ? ' checked' : '') . '> ' . $label . ' · ' . $min . '</label>';
            }
            echo '</fieldset><p>Per al contingut, indica pàgines o categories. Els colors afecten tot el web i sempre requereixen aprovació interna. Per previsualitzar, el navegador del client rebrà les fonts LESS del tema i el LESS personalitzat. Separa els valors amb comes. Les exclusions tenen prioritat.</p><div class="access-fields">';
            foreach (['style_vars'=>'Colors globals (p. ex. @global-primary-background)','ids'=>'ID de continguts','categories'=>'ID de categories','exclude'=>'ID exclosos','fields'=>'Camps (claus ACF o ID de Joomla)'] as $key=>$label) {
                echo '<label>' . $label . ' <input name="access[' . $key . ']" value="' . $esc(implode(', ', $p[$key] ?? [])) . '"></label>';
            }
            echo '</div><div style="display:flex;gap:8px;flex-wrap:wrap">';
            foreach ($id ? ['update'=>'Desa permisos','rotate'=>'Renova la credencial','revoke'=>'Revoca l’accés'] : ['create'=>'Crea accés'] as $key=>$label) {
                echo '<button type="submit" class="button btn btn-outline-primary" name="access[action]" value="' . $key . '">' . $label . '</button> ';
            }
            echo '</div></form></details>';
        }
        echo '</details></section>';
    }
}
