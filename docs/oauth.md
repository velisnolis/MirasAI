# Accés dels clients amb OAuth

Disponible des de MirasAI 0.23.0 per a WordPress i Joomla instal·lats a l’arrel d’un domini HTTPS.

## Connexió

1. A MirasAI, obriu **Accessos i permisos de clients**. Assigneu el compte del CMS, el perfil, les eines i els continguts. Per a OAuth, compartiu només l’URL del connector. Reserveu la credencial manual per als clients que fan servir el mecanisme anterior.
2. El client afegeix `https://web.example/mirasai/mcp` com a servidor MCP remot. Ha de seleccionar OAuth amb registre automàtic (DCR). Si l’assistent demana escollir entre CIMD i DCR, seleccioneu DCR.
3. El client s’identifica al web, revisa l’assistent i els permisos i accepta o cancel·la. En renovar els permisos del panell, cal tornar a donar consentiment.
4. Per comprovar la identitat, demaneu a l’assistent que executi `access__me`. Els noms externs substitueixen la barra per dos guions baixos. Dins dels arguments d’una proposta es mantenen noms com `content/update`.
5. Per retirar una connexió, obriu `https://web.example/mirasai/oauth/connections` amb el compte del client. Cada compte pot tenir una connexió activa per assistent. Tornar a connectar el mateix assistent en substitueix la sessió quan es bescanvia el codi.

El circuit va de l’assistent al CMS. No necessita el router ni el Mac de l’equip. L’edició segueix el [circuit de propostes](agent-routes.md#editorial-workflow-for-delegated-users). Per als [colors globals de YOOtheme](browser-style.md), el client i l’administrador compilen al navegador. L’equip conserva el router local per a l’edició completa.

## Requisits del servidor

El servidor ha d’enviar la capçalera Authorization al PHP i dirigir aquestes rutes al controlador frontal del CMS, sense memòria cau. No desactiveu les restriccions d’accés a la resta del web. Els serveis remots han de poder arribar a les rutes MCP, de descobriment i de registre, bescanvi i revocació. L’usuari necessita accés al formulari d’autorització i al sistema d’identificació del CMS.

En Apache amb Joomla sense reescriptura, aquestes regles al directori arrel inclouen la ruta nova de revisió d’estil. Al laboratori es va validar [la revisió per HTTPS](browser-style.md#segona-prova-amb-https-real) amb una regla específica per a `/mirasai/style`. Comproveu la configuració existent abans d’afegir-les. No cal activar la reescriptura global de Joomla.

```apache
RewriteEngine On
RewriteRule ^mirasai/mcp$ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteRule ^(mirasai/(mcp|style|oauth/(authorize|register|token|revoke|connections))|\.well-known/oauth-(protected-resource/mirasai/mcp|authorization-server/mirasai/oauth))$ index.php [L]
```

Un POST anònim a `/mirasai/mcp` ha de tornar 401 amb `WWW-Authenticate` i l’URL de metadades. L’emissor és `https://web.example/mirasai/oauth`. S’admeten clients públics amb PKCE S256 i identificador de recurs exacte. El registre accepta una única adreça de retorn de la llista següent.

- Claude · `https://claude.ai/api/mcp/auth_callback`
- ChatGPT · `https://chatgpt.com/connector_platform_oauth_redirect`

El codi caduca en 90 segons i el token d’accés en 15 minuts. L’abast `mirasai offline_access` permet renovar la connexió fins a 30 dies des de l’autorització. Reutilitzar un token de renovació substituït invalida la sessió corresponent. No registreu capçaleres ni cossos amb credencials.

## Límits de la validació

El 13 de desembre de 2026, Claude i ChatGPT han connectat amb WordPress i Joomla als dos laboratoris de cPanel. Des de xats nous, tots dos han executat `access__me` i han obtingut la identitat i el perfil de consulta correctes a cada web. Aquesta prova no cobreix l’edició ni la renovació des dels assistents reals.

Claude i ChatGPT han completat el registre dinàmic als dos webs. Al WordPress de laboratori, Imunify Security 4.2.0 amb el perfil `balanced` limitava les peticions de descoberta de ChatGPT (HTTP 429). En repetir la prova amb una excepció temporal per als dos camins públics de metadades, les tres rondes de descoberta han retornat HTTP 200 i el registre ha retornat HTTP 201 sense introduir cap identificador manualment.

- `/.well-known/oauth-protected-resource/mirasai/mcp`
- `/.well-known/oauth-authorization-server/mirasai/oauth`

Imunify aplica aquestes excepcions també als subcamins. MirasAI no les configura automàticament. Al laboratori s’han retirat després de la prova. Les rutes MCP, de registre, d’autorització, de token i de revocació han continuat protegides per Imunify.

També s’ha provat el registre previ del client públic amb l’identificador a la configuració avançada de ChatGPT, autenticació de client `none` i PKCE. No introduïu la credencial manual del CMS en aquest camp.

Si el registre automàtic falla, comproveu les respostes de les rutes de descobriment abans de canviar la configuració del servidor. Un client que sol·liciti altres adreces de retorn, CIMD o credencials confidencials no es podrà connectar amb aquesta configuració.

Referències de [MCP](https://modelcontextprotocol.io/specification/latest/basic/authorization), [Claude](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp) i [OpenAI](https://developers.openai.com/plugins/build/auth).
