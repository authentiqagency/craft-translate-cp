<?php

namespace authentiqagency\translate\controllers;

use authentiqagency\translate\models\Settings;
use authentiqagency\translate\Plugin;
use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use Throwable;
use yii\web\Response;

class TranslateController extends Controller
{
    protected array|bool|int $allowAnonymous = false;

    public function actionTrigger(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireLogin();

        $entryId = Craft::$app->getRequest()->getRequiredBodyParam('entryId');

        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        $sourceSite = null;

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($site->language === $settings->sourceLanguage) {
                $sourceSite = $site;
                break;
            }
        }

        $sourceSite ??= Craft::$app->getSites()->getPrimarySite();

        $entry = Entry::find()
            ->id($entryId)
            ->siteId($sourceSite->id)
            ->status(null)
            ->one();

        if (!$entry) {
            return $this->asFailure('Entry not found.');
        }

        $endpoint = $settings->getParsedEndpointUrl();
        $token = $settings->getParsedToken();

        if (!$endpoint || !$token) {
            return $this->asFailure('Translate endpoint/token not configured - check the plugin settings.');
        }

        try {
            Craft::createGuzzleClient()->post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'x-token' => $token,
                ],
                'json' => [
                    'name' => 'afterSave',
                    'senderClass' => 'craft\\elements\\Entry',
                    'force' => true,
                    'sender' => [
                        'canonicalId' => $entry->canonicalId ?: $entry->id,
                        'siteId' => $sourceSite->id,
                        'ref' => $entry->ref,
                        'isRevision' => false,
                        'isDraft' => false,
                    ],
                ],
                'timeout' => 30,
            ]);
        } catch (Throwable $e) {
            return $this->asFailure('Translate request failed: ' . $e->getMessage());
        }

        return $this->asSuccess('Translation triggered.');
    }
}
