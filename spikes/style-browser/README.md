# Compilació de YOOtheme Style en un Web Worker

Prova del 13/12/2026 amb el compilador de MirasAI 0.24.0. Es van obtenir les fonts dels dos CMS en mode CLI dins de CageFS amb `TemplateStyleSourcesTool`. Cap dels dos tenia un identificador d’estil explícit. Es va demanar `style_id: "fuse"` amb `apply_active_overrides: true`. Els ETag de configuració i CSS coincidien abans i després.

Playwright obre contextos nous en Chromium 158, Firefox 159 i WebKit 27.2 al Mac. Intercepta la pàgina i el worker i els serveix des de memòria amb les URL dels laboratoris. La resta de peticions queden bloquejades. No es van observar peticions externes. El procés del router i cada motor reben els mateixos fitxers i variables. Es compara tot el text del CSS original, minificat i RTL. Els prefixos SHA-256 següents identifiquen el CSS minificat LTR.

| Laboratori i versió de YOOtheme | Fonts | Base | Canvi | Importació de tema fill simulada |
|---|---:|---|---|---|
| WordPress 5.1.0-beta.2 | 288 | a3d4a69ea498f7d0 | c150afbeba03c70c | e19b298041450efd |
| Joomla 5.1.0-beta.1 instal·lada | 280 | Error de fitxer absent en tots els motors i al router | — | — |
| Joomla 5.1.0-beta.1 amb una importació omesa només per diagnosi | 280 | 3282ebe08af42ec3 | 738f45a8e412c4fb | 4696f6878ad737ee |
| Joomla 5.0.57 arxivada | 274 | 8166f1ae97854089 | 85a52e363babaa51 | eea373edcd32b3cf |

El ZIP original de la beta de Joomla conté la referència de `less/platform.less` a `../packages/theme-joomla/less/dialog.less` però no el fitxer. Tots els estils de la instal·lació que s’han inspeccionat importen `platform.less`. La prova amb 5.0.57 va carregar el tema arxivat en un directori privat temporal, va resoldre Fuse amb el helper de Joomla i va normalitzar el prefix temporal a l’arrel web. Va emprar el worker d’aquell mateix paquet. No es va reinstal·lar el tema.

Les variants vàlides coincideixen als tres motors. El canvi inclou color, família tipogràfica, operacions LESS, referències d’imatge i una importació CSS explícita de Google Fonts. Un import remot sense `(css)` va fallar en la prova inicial del router. No es van descarregar fonts ni validar la localització en desar. No hi havia cap tema fill actiu. El cas sintètic afegeix un fitxer LESS a un directori germà i una ruta relativa d’imatge.

Es va comprovar el rebuig d’una variable indefinida. Tancar la pestanya després d’enviar la feina al worker va interrompre la petició. Una pestanya nova va recompilar la proposta conservada pel procés de proves amb el mateix CSS. Caldrà desar la proposta al CMS per reprendre-la, tornar a validar permisos i ETag i descartar resultats incomplets. La prova no implementa persistència, previsualització visual, escriptura ni verificació de CSS publicat. La coincidència de CSS en una prova controlada no autentica el CSS enviat per un navegador de client.

## Repetició

Passeu per entrada estàndard un objecte JSON per línia amb `host` (nom sense esquema), `version`, `sources` (resposta de `template/style-sources` amb imports) i `workerSource` (text complet del worker del mateix paquet). No deseu aquests continguts al repositori. Passeu un SHA-256 verificat de manera independent per registre, en el mateix ordre. Cal Playwright amb els tres motors instal·lats. Si no es resol localment, definiu `PLAYWRIGHT_MODULE` amb el camí absolut del mòdul.

```sh
node spikes/style-browser/check.mjs "$WP_SHA256" "$JOOMLA_SHA256"
```

Per defecte el fitxer absent atura la prova. Només per reproduir la diagnosi d’aquesta beta feu servir `DIAGNOSE_MISSING_DIALOG=1`. S’exigeix que el cas intacte falli i es comparen a part les variants en memòria. No s’ha d’aplicar aquesta omissió a un web.
