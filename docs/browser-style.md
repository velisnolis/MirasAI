# Revisió de colors de YOOtheme al navegador

El client pot proposar canvis de color que afecten tot el web. Sempre els ha de publicar un administrador diferent de l’autor, també amb el perfil avançat. El mode de només esborrany permet previsualitzar però impedeix enviar a revisió.

## Configuració

1. Comproveu que hi ha un estil de YOOtheme actiu i desat explícitament. Si surt `no_style`, l’equip ha de triar i desar primer la família d’estil al personalitzador. El client no pot triar-la. Cal que la instal·lació tingui totes les importacions LESS i un worker accessible al mateix domini.
2. En un domini HTTPS amb el CMS a l’arrel, feu arribar `/mirasai/style` al controlador del CMS, amb GET i POST, sense memòria cau. Vegeu [les regles per a Apache](oauth.md). El servidor ha d’admetre un POST JSON amb els dos CSS minificats. Cal iniciar sessió al web, també a la part pública de Joomla.
3. Al panell de MirasAI, seleccioneu un editor o un client avançat i activeu la lectura d’estil i les propostes. L’historial i la reversió són permisos separats. Indiqueu entre 1 i 20 noms de colors globals, per exemple `@global-primary-background, @global-color`. Trieu noms que existeixin a l’estil concret. Si només marqueu eines d’estil, podeu deixar buits els ID de contingut i categoria.
4. Abans de donar accés, comproveu que el LESS del tema i el personalitzat es poden compartir amb aquest usuari. La compilació local del navegador exigeix enviar-los a l’autor. La pàgina compara components de mostra en marcs aïllats, sense scripts ni fonts externes. La tipografia i la disposició poden diferir de les pàgines reals.

## Circuit

- `style/read` retorna l’ETag i les personalitzacions permeses. Un valor nul indica herència. Els noms OAuth fan servir dos guions baixos en lloc de la barra.
- `style/propose` rep `{"if_match":"<etag>","vars":{"@global-primary-background":"#1267ab"}}`. Desa un esborrany i torna `review_url`. Si es tanca la pestanya, es pot repetir la compilació obrint l’enllaç. No hi ha cap procés de compilació en segon pla.
- L’autor revisa la mostra i confirma. Només s’envien les empremtes SHA-256 dels resultats LTR i RTL, juntament amb l’acció, la confirmació i el testimoni de sessió de la proposta.
- L’administrador obre la proposta des del panell o l’enllaç, recompila amb el worker del web i revisa la diferència. Només la seva sessió pot enviar CSS per publicar. Les empremtes vinculen les dues previsualitzacions. La confiança en el CSS final depèn del navegador de l’administrador. El CMS comprova les fonts, els permisos, la sessió i la versió, fa una simulació i aplica l’escriptura protegida amb còpia privada.
- `style/history` mostra fins a 100 propostes recents pròpies de la concessió actual. Canviar els permisos invalida les propostes anteriors. `style/revert` rep `change_id` i genera una proposta inversa si encara coincideix la versió publicada. Restaura les variables anteriors, inclosa l’herència, i torna a requerir revisió. No recupera fitxers antics del tema.
- Si es perd la connexió durant la publicació, comproveu l’historial i l’estat real del web abans de repetir l’operació. Una proposta que queda en curs requereix verificació de l’equip.

## Validació del 13 de desembre de 2026

A la primera prova es van fer servir còpies privades dels dos laboratoris de cPanel, taules temporals i Fuse com a estil explícit. Chromium va carregar la pàgina de revisió i el worker a través d’un adaptador de proves en memòria. El gestor MCP i els escriptors PHP reals es van executar dins de CageFS. La prova no va passar pel login HTTP, les regles d’Apache, el tallafoc ni el panell d’administració.

WordPress amb YOOtheme 5.1.0-beta.2 i Joomla amb el paquet arxivat 5.0.57 van mostrar el color proposat #1267ab i el color heretat #303033 en revertir. Es van validar la reobertura, la publicació, la relectura, l’historial, els conflictes i el bloqueig de CSS manipulat, revisions repetides i accessos revocats. La beta 5.1.0-beta.1 de Joomla va bloquejar la confirmació perquè manca `dialog.less`. Vegeu la [comparació amb el router](../spikes/style-browser/README.md).

### Segona prova amb HTTPS real

Es van construir els dos ZIP des de `ce348ca`, encara amb la versió 0.24.0 al manifest, i se’n va comprovar la suma SHA-256 al servidor. Els dominis de laboratori van servir còpies temporals del CMS amb taules separades i Fuse actiu. Chromium va connectar per HTTPS des de la IP admesa mitjançant un túnel SSH. Es van mantenir les restriccions d’IP i el tallafoc. La prova no cobreix l’accés des d’una IP externa ni la instal·lació pel canal d’actualitzacions.

En tots dos CMS es van crear permisos des del panell, es va fer una proposta per MCP amb credencial individual i es va obrir l’enllaç en una sessió de client independent. Després d’iniciar sessió, el navegador va tornar a la proposta i va descarregar el worker del domini. L’administrador va obrir la revisió des del panell. A Joomla va caldre iniciar sessió també a la part pública. Es van publicar i revertir els colors dues vegades per plataforma.

| CMS i YOOtheme | POST de publicació | CSS sol·licitat per la portada | Resultat |
|---|---:|---|---|
| WordPress amb YOOtheme 5.1.0-beta.2 | 639.162 bytes | `theme.1.css` | HTTP 200 |
| Joomla amb YOOtheme 5.0.57 | 947.195 bytes | `theme.13.css` | HTTP 200 |
| Joomla amb YOOtheme 5.1.0-beta.1 | Cap | No aplicable | Falta `dialog.less` i el botó queda ocult |

La confirmació del client ocupava 255 bytes. Després de publicar, la resposta CSS de la portada i la variant RTL contenien `#1267ab`. Després de revertir, el color havia desaparegut i la relectura de les variables coincidia amb l’estat inicial. L’historial identificava l’autor i el revisor. El servidor va tornar HTTP 409 en intentar publicar com a client, presentar un testimoni de sessió invàlid, obrir una proposta desfasada o recuperar una proposta després de revocar l’accés.

Es van restaurar els directoris originals i es van comprovar les empremtes dels CSS i dels fitxers `.htaccess`. Les portades tornaven HTTP 200 des de la IP admesa i 403 des de fora. No es van provar les connexions OAuth dels assistents en aquesta passada.

Les proves de contracte s’executen amb `php docker/test-browser-style.php` i formen part de `npm test`.
