<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

/** The CMS dashboard checks administrator privileges and CSRF before passing a submission here. */
final class ClientPanel
{
    private const GLOBAL_READS = [
        'menu/item-list'=>'Llistar elements dels menús',
        'template/list'=>'Llistar plantilles',
        'template/read'=>'Llegir plantilles globals i dissenys dels continguts autoritzats',
        'template/style-read'=>'Llegir el LESS i el CSS del web',
        'system/info'=>'Consultar informació del sistema',
        'system/diagnose'=>'Consultar el diagnòstic del sistema',
    ];

    private const SCOPED_READS = [
        'content/list'=>'Llistar continguts autoritzats',
        'template/element-list'=>'Llistar elements del Builder',
        'template/element-read'=>'Llegir un element del Builder',
    ];

    private const PRESETS = [
        'Client editorial'=>['content/list','content/read','template/element-list','template/element-read'],
        'SEO'=>['content/list','content/read','seo/audit','seo/performance','seo/queries','seo/inspect','seo/compare','seo/opportunities'],
        'Dissenyador'=>['template/element-list','template/element-read','style/read'],
        'Manteniment de només lectura (global)'=>['system/info','system/diagnose'],
    ];

    private const LABELS = [
        ...self::SCOPED_READS,
        ...self::GLOBAL_READS,
        'style/read'=>'Consultar només els colors indicats',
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
        'template/element-update-props'=>'Editar text i titulars del Builder',
        'template/copy-blocks'=>'Duplicar panells i files amb un panell i imatges (sense blocs HTML)',
        'template/element-move'=>'Moure elements dins del mateix contingut',
        'content/update'=>'Publicar o retirar pàgines o articles compatibles',
    ];

    public static function submit(array $data): ?string
    {
        $id = filter_var($data['user_id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id) {
            throw new \InvalidArgumentException('Selecciona un usuari vàlid.');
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

    private static function picker(string $key, string $label, array $values): void
    {
        echo '<div data-picker="'.$key.'"><input type="hidden" name="access['.$key.']" value="'.
            htmlspecialchars(implode(',', $values), ENT_QUOTES, 'UTF-8').'">';
        echo '<label>'.$label.'<input type="search" placeholder="Cerca per nom"></label>';
        echo '<select aria-label="'.$label.' · resultats"><option value="">Selecciona…</option></select>';
        echo '<div class="access-selected" aria-live="polite"></div></div>';
    }

    public static function render(string $csrf, ?array $data): void
    {
        $esc = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lookup = admin_url('admin.php?page=mirasai');
        require __DIR__.'/ClientPanelView.php';
        echo '<section class="mirasai-access"><details' . ($data !== null ? ' open' : '') . '><summary>Accessos i permisos de clients</summary>';
        echo '<details><summary>Connexió amb OAuth</summary>';
        $base = home_url();
        echo '<p>Per connectar un assistent amb OAuth, comparteix només aquesta URL amb el client.</p>';
        echo '<code>'.$esc(rtrim($base,'/').'/mirasai/mcp').'</code>';
        echo '<p>El client pot revisar i retirar els accessos a <a href="'.$esc(rtrim($base,'/').'/mirasai/oauth/connections').'">Assistents connectats</a>. Si canvies els permisos, haurà de tornar a autoritzar l’assistent.</p></details>';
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
        $roles = ['viewer'=>'Consulta','editor'=>'Editor','advanced'=>'Avançat'];
        $ids = ClientStore::ids();
        echo '<h3>Accessos de clients ('.count($ids).')</h3>';
        foreach (array_merge([0], $ids) as $id) {
            $p = $id ? ClientStore::read($id) : [];
            $user = $id ? ClientStore::user($id) : null;
            $name = $user->display_name ?? $user->name ?? 'Compte inactiu';
            $summary = $id ? $name.' · #'.$id.' · '.($roles[$p['role']] ?? '') : 'Nou accés';
            echo '<details><summary>'.$esc($summary).'</summary><form method="post" autocomplete="off">'.$csrf;
            echo '<div class="access-grid">';
            if ($id) {
                echo '<input type="hidden" name="access[user_id]" value="'.(int) $id.'">';
            } else {
                self::picker('user_id', 'Usuari', []);
            }
            echo '<label>Perfil<select name="access[role]">';
            foreach ($roles as $role=>$label) {
                echo '<option value="' . $role . '"' . (($p['role'] ?? '') === $role ? ' selected' : '') . '>' . $label . '</option>';
            }
            echo '</select></label><label>Publicació<select name="access[mode]">';
            foreach ([''=>'Per defecte del perfil','draft'=>'Només esborrany','supervised'=>'Aprovació interna','autonomous'=>'Confirmació del client'] as $mode=>$label) {
                echo '<option value="' . $mode . '"' . (($p['mode'] ?? '') === $mode ? ' selected' : '') . '>' . $label . '</option>';
            }
            echo '</select></label></div><h3>Eines permeses</h3>';
            echo '<p>Canviar de perfil desmarca les eines incompatibles. Els permisos del web continuen vigents.</p>';
            echo '<p>Aplicar una plantilla substitueix les eines marcades i selecciona el perfil Consulta. Revisa els permisos abans de desar.</p>';
            echo '<div class="access-actions"><label>Plantilla de permisos <select data-preset><option value="">Tria una plantilla…</option>';
            foreach (self::PRESETS as $title=>$tools) {
                echo '<option value="'.implode(',', $tools).'">'.$title.'</option>';
            }
            echo '</select></label><button type="button" class="button btn btn-outline-secondary" data-apply>Aplica la plantilla</button></div>';
            echo '<div class="access-grid access-tools">';
            foreach (['content'=>'Contingut','template'=>'Builder','seo'=>'SEO','fields'=>'Camps','style'=>'Colors globals','global'=>'Lectures globals'] as $group=>$title) {
                echo '<fieldset><legend>'.$title.'</legend>';
                if ($group === 'global') {
                    echo '<p><strong>Atenció. Cada permís dona accés a dades de tot el web, fora de les categories i exclusions.</strong> La lectura de plantilles per ID de contingut continua limitada a l’abast autoritzat.</p>';
                }
                foreach (self::LABELS as $tool=>$label) {
                    $global = isset(self::GLOBAL_READS[$tool]);
                    if ($global ? $group !== 'global' : !str_starts_with($tool, $group.'/')) continue;
                    $optionalRead = $global || isset(self::SCOPED_READS[$tool]) || $tool === 'style/read';
                    $level = in_array($tool, ClientAccess::ceiling('viewer'), true) ? 0 :
                        (in_array($tool, ClientAccess::ceiling('editor'), true) ? 1 : 2);
                    $default = !$optionalRead && !$level && $group !== 'fields';
                    $checked = $id ? in_array($tool, $p['tools'], true) : $default;
                    echo '<label><input type="checkbox" name="access[tools][]" value="'.$tool.'" data-level="'.$level.'"'.
                        ($global || $group === 'style' ? '' : ' data-scoped').
                        ($checked ? ' checked' : '').'> '.$label.
                        ($level ? ' · '.array_values($roles)[$level] : '').'</label>';
                }
                echo '</fieldset>';
            }
            echo '</div><h3>Abast del contingut</h3><p>Tria continguts o categories excepte si només actives lectures globals o eines de color. Les exclusions tenen prioritat. Si actives eines de camps, tria també els camps.</p>';
            echo '<div class="access-grid">';
            foreach (['ids'=>'Continguts','categories'=>'Categories','exclude'=>'Continguts exclosos','fields'=>'Camps'] as $key=>$label) {
                self::picker($key, $label, $p[$key] ?? []);
            }
            echo '</div><details><summary>Colors globals del web</summary>';
            echo '<p>Si actives les eines de color, indica d’1 a 20 variables separades per comes. Els canvis afecten tot el web i requereixen aprovació interna. Per previsualitzar-los, el navegador del client rebrà les fonts LESS del tema i el LESS personalitzat.</p>';
            echo '<div class="access-grid"><label>Variables de color<input name="access[style_vars]" placeholder="@global-primary-background" value="'.$esc(implode(', ', $p['style_vars'] ?? [])).'"></label></div></details>';
            echo '<p role="alert" hidden></p>';
            echo '<p>Els canvis confirmats poden afectar contingut publicat. Si canvies els permisos, el client haurà de tornar a autoritzar l’assistent.</p><div class="access-actions">';
            foreach ($id ? ['update'=>'Desa permisos','rotate'=>'Renova la credencial','revoke'=>'Revoca l’accés'] : ['create'=>'Crea accés'] as $key=>$label) {
                echo '<button type="submit" class="button btn '.(in_array($key, ['create','update'], true) ? 'button-primary btn-primary' : 'btn-outline-secondary').'" name="access[action]" value="' . $key . '">' . $label . '</button> ';
            }
            echo '</div></form></details>';
        }
        echo '</details></section>';
    }
}
