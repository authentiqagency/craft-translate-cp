# craft-translate-cp

Adds a **"Translate now"** button to the Craft entry edit page, which
manually triggers a [craft-translate](https://github.com/authentiqagency/craft-translate)
translation run for that entry - even when its content hasn't changed,
bypassing craft-translate's unchanged-content guard. Which translation
provider is used (DeepL, Claude, Azure Translator) is configurable in the
plugin settings.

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
Control Panel's Settings → Plugins).

Two settings are deploy-time only, set via `config/translate.php` (or an
environment variable referenced from it) rather than the CP form, since
they're not something an editor should hand-type:

- **`endpointUrl`** - the craft-translate **base** URL, e.g.
  `$TRANSLATE_ENDPOINT_URL` resolving to `https://vendomat.ch/api/translate`.
  The selected provider's route segment is appended automatically
  (`/deepl`, `/claude`, `/azure`, ...) - see `Settings::getProviderEndpointUrl()`.
- **`token`** - shared secret sent as the `x-token` header; must match the
  endpoint's configured translate token. Same env-var-reference support.

The rest is configurable under **Settings → Translate** in the Control
Panel:

- **Translation Provider** - which craft-translate route/engine to use
  (DeepL, Claude, Azure Translator - see `Settings::PROVIDERS`). The
  settings screen shows a short description and a link to where to create
  an API key for each; the key itself is configured as an env var on the
  craft-translate side, not here.
- **Source Language** - the site language considered the translation
  source. Defaults to `de`.
- **Target Languages** - site languages the button translates into. Leave
  all unchecked (the default) to translate into every language the entry
  exists in - the behaviour before this setting existed.
- **Excluded Sections** - comma-separated section handles to never show the
  button on (e.g. a staff directory).

With more than one target language, an arrow next to the button opens a
menu to translate into a single language ("Only FR") instead of all of them.

Note: this setting only affects the manual **"Translate now"** button. The
automatic on-save translation is fired by the separate `craftcms/webhooks`
plugin, whose webhook target URL is configured independently under
**Settings → Webhooks** - keep it pointed at the same
`{endpointUrl}/{provider}` when you switch providers here.
