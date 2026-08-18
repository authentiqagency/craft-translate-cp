<?php

namespace authentiqagency\translate\models;

use craft\base\Model;
use craft\helpers\App;

class Settings extends Model
{
    /**
     * The craft-translate `/api/translate` endpoint URL. Not exposed in the
     * CP settings form - set via `config/translate.php` (or an environment
     * variable referenced from it), since it's deploy-time configuration,
     * not something an editor would ever hand-type.
     */
    public string $endpointUrl = '';

    /**
     * Shared secret sent as the `x-token` header. Same reasoning as
     * endpointUrl: config-file/env-var only, not in the CP form.
     */
    public string $token = '';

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

    public function getParsedEndpointUrl(): string
    {
        return (string) App::parseEnv($this->endpointUrl);
    }

    public function getParsedToken(): string
    {
        return (string) App::parseEnv($this->token);
    }

    protected function defineRules(): array
    {
        return [
            [['sourceLanguage'], 'required'],
        ];
    }
}
