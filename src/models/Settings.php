<?php

namespace authentiqagency\translate\models;

use craft\base\Model;
use craft\helpers\App;

class Settings extends Model
{
    /**
     * The craft-translate `/api/translate` endpoint URL. May reference an
     * environment variable, e.g. `$TRANSLATE_ENDPOINT_URL`.
     */
    public string $endpointUrl = '';

    /**
     * Shared secret sent as the `x-token` header. May reference an
     * environment variable, e.g. `$TRANSLATE_TOKEN`.
     */
    public string $token = '';

    /**
     * The site language (craft\models\Site::$language) considered the
     * translation source - the button only appears when editing an entry
     * on a site with this language.
     */
    public string $sourceLanguage = 'de';

    /**
     * Comma-separated section handles to never show the button on (e.g. a
     * staff directory whose names/personal fields shouldn't be machine
     * translated).
     */
    public string $excludedSections = '';

    public function getParsedEndpointUrl(): string
    {
        return (string) App::parseEnv($this->endpointUrl);
    }

    public function getParsedToken(): string
    {
        return (string) App::parseEnv($this->token);
    }

    /**
     * @return string[]
     */
    public function getExcludedSectionHandles(): array
    {
        return array_filter(array_map('trim', explode(',', $this->excludedSections)));
    }

    protected function defineRules(): array
    {
        return [
            [['endpointUrl', 'token', 'sourceLanguage'], 'required'],
        ];
    }
}
