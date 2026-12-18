<?php

namespace authentiqagency\translate\models;

use craft\base\Model;
use craft\helpers\App;

class Settings extends Model
{
    /**
     * Translation providers this plugin can trigger, keyed by the
     * craft-translate route segment (`/api/translate/{key}` on the
     * frontend - see getProviderEndpointUrl()). Purely informational/UI
     * metadata: the description and apiKeyUrl are shown on the settings
     * screen, but the actual API key for whichever provider is selected is
     * deploy-time configuration on the craft-translate (Next.js) side, not
     * something entered here.
     */
    public const PROVIDERS = [
        'deepl' => [
            'label' => 'DeepL',
            'description' => 'Meist die beste Übersetzungsqualität für Deutsch als Quellsprache. Seit Juli 2026 nur noch als Abo (ab $26/Monat), kein reines Pay-as-you-go mehr.',
            'apiKeyUrl' => 'https://www.deepl.com/en/your-account/keys',
        ],
        'claude' => [
            'label' => 'Claude (Anthropic)',
            'description' => 'LLM-basierte Übersetzung. Bei kleinem Volumen mit Abstand am günstigsten, rein nutzungsbasiert ohne Abo-Zwang, gute Qualität für Marketing-/CMS-Texte.',
            'apiKeyUrl' => 'https://console.anthropic.com/settings/keys',
        ],
        'azure' => [
            'label' => 'Azure AI Translator',
            'description' => 'Microsoft-Übersetzungs-Engine. Günstigster klassischer Pay-as-you-go-Tarif; der F0-Tarif enthält dauerhaft 2 Mio. Zeichen/Monat gratis.',
            'apiKeyUrl' => 'https://portal.azure.com/#create/Microsoft.CognitiveServicesTextTranslation',
        ],
    ];

    /**
     * The craft-translate base URL, without the provider segment - that's
     * appended automatically from translateProvider, see
     * getProviderEndpointUrl(). Not exposed in the CP settings form - set
     * via `config/translate.php` (or an environment variable referenced
     * from it), since it's deploy-time configuration, not something an
     * editor would ever hand-type.
     */
    public string $endpointUrl = '';

    /**
     * Shared secret sent as the `x-token` header. Same reasoning as
     * endpointUrl: config-file/env-var only, not in the CP form.
     */
    public string $token = '';

    /**
     * Which translation engine to use - selects the craft-translate route
     * this plugin posts to (`{endpointUrl}/{translateProvider}`). The
     * matching API key must already be configured as an env var on the
     * craft-translate side; see PROVIDERS[...]['apiKeyUrl'] for where to
     * create one.
     */
    public string $translateProvider = 'azure';

    /**
     * The site language (craft\models\Site::$language) considered the
     * translation source - the button only appears when editing an entry
     * on a site with this language.
     */
    public string $sourceLanguage = 'de';

    /**
     * Section handles to never show the button on (e.g. a staff directory
     * whose names/personal fields shouldn't be machine translated).
     *
     * @var string[]
     */
    public array $excludedSections = [];

    /**
     * Site languages the button translates into. Empty means every
     * language the entry exists in (the behaviour before this setting
     * existed), so projects that never set it keep working unchanged.
     *
     * @var string[]
     */
    public array $targetLanguages = [];

    public function getProviders(): array
    {
        return self::PROVIDERS;
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // A checkbox select with nothing checked posts an empty string
        foreach (['excludedSections', 'targetLanguages'] as $name) {
            if (array_key_exists($name, $values) && !is_array($values[$name])) {
                $values[$name] = array_values(array_filter((array) $values[$name]));
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    /**
     * Whether the button may translate into a site with this language.
     */
    public function isTargetLanguage(string $language): bool
    {
        return $this->targetLanguages === [] || in_array($language, $this->targetLanguages, true);
    }

    public function getParsedEndpointUrl(): string
    {
        return (string) App::parseEnv($this->endpointUrl);
    }

    public function getParsedToken(): string
    {
        return (string) App::parseEnv($this->token);
    }

    /**
     * The full endpoint URL for the currently selected provider, i.e.
     * `{endpointUrl}/{translateProvider}` - matches the craft-translate
     * Next.js route structure (`/api/translate/deepl`,
     * `/api/translate/claude`, `/api/translate/azure`, ...).
     */
    public function getProviderEndpointUrl(): string
    {
        return rtrim($this->getParsedEndpointUrl(), '/') . '/' . $this->translateProvider;
    }

    protected function defineRules(): array
    {
        return [
            [['sourceLanguage'], 'required'],
            [['translateProvider'], 'required'],
            [['translateProvider'], 'in', 'range' => array_keys(self::PROVIDERS)],
        ];
    }
}
