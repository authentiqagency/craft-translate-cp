# craft-translate-cp

Adds a **"Translate now"** button to the Craft entry edit page, which
manually triggers a [craft-translate](https://github.com/authentiqagency/craft-translate)
(DeepL) translation run for that entry - even when its content hasn't
changed, bypassing craft-translate's unchanged-content guard.

The button is shown on every section except those listed in the plugin's
"Excluded Sections" setting, and only when editing an entry on the
configured source-language site.

## Installation

In the Craft project's `composer.json`, add this repository and require the
package:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "git@github.com:authentiqagency/craft-translate-cp.git"
        }
    ]
}
```

```
composer require authentiqagency/craft-translate-cp
```

This is a private repository, so whatever runs Composer needs SSH access to
it. Under ddev, run `ddev auth ssh` once (interactively, in a real terminal)
to forward your host SSH agent into the container.

Then install the plugin (`php craft plugin/install translate`, or via the
Control Panel's Settings → Plugins), and configure it under
**Settings → Translate**:

- **Translate Endpoint URL** - the craft-translate `/api/translate` URL. Can
  be a literal value or an environment variable reference, e.g.
  `$TRANSLATE_ENDPOINT_URL`.
- **Translate Token** - shared secret sent as the `x-token` header; must
  match the endpoint's configured translate token. Same env-var-reference
  support.
- **Source Language** - the site language considered the translation
  source. Defaults to `de`.
- **Excluded Sections** - comma-separated section handles to never show the
  button on (e.g. a staff directory).
