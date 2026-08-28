<?php

namespace authentiqagency\translate\controllers;

use authentiqagency\translate\models\Settings;
use authentiqagency\translate\Plugin;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\web\Controller;
use Throwable;
use yii\base\InvalidArgumentException;
use yii\web\Response;

class TranslateController extends Controller
{
    // field-types is called by craft-translate itself (server-to-server,
    // authenticated via the GraphQL schema token below), not from a
    // logged-in CP session - trigger still requires one.
    protected array|bool|int $allowAnonymous = ['field-types'];

    /**
     * Returns every field in the project with its underlying Craft field
     * type (e.g. `craft\ckeditor\Field`, `craft\fields\PlainText`), so
     * craft-translate can classify which fields are translatable content
     * without needing a hand-maintained field-name whitelist per project.
     *
     * Authenticated via the same GraphQL schema token craft-translate
     * already holds, sent as `Authorization: Bearer <token>` - no separate
     * secret to configure.
     */
    public function actionFieldTypes(): Response
    {
        $this->requireAcceptsJson();

        $authHeader = Craft::$app->getRequest()->getHeaders()->get('Authorization', '');
        $token = preg_replace('/^Bearer\s+/i', '', (string) $authHeader);

        try {
            Craft::$app->getGql()->getTokenByAccessToken($token);
        } catch (InvalidArgumentException) {
            $this->response->setStatusCode(401);

            return $this->asJson(['message' => 'Invalid token.']);
        }

        // Walk every entry type's field layout rather than the global fields
        // list: Craft 5 lets a reused field (e.g. one shared "Rich Text"
        // field) be given a different handle per layout, and it's that
        // per-layout handle - not the field's own global handle - that
        // shows up in GraphQL. Includes Matrix nested "entry types" too,
        // since craft\services\Entries::getAllEntryTypes() covers those.
        $fields = [];
        $seenHandles = [];

        foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
            foreach ($entryType->getFieldLayout()->getElementsByType(CustomField::class) as $layoutField) {
                $handle = $layoutField->attribute();

                if ($handle === '' || isset($seenHandles[$handle])) {
                    continue;
                }

                try {
                    $field = $layoutField->getField();
                } catch (Throwable) {
                    continue;
                }

                $seenHandles[$handle] = true;
                $fields[] = [
                    'handle' => $handle,
                    'name' => $field->name,
                    'type' => get_class($field),
                ];
            }
        }

        return $this->asJson(['fields' => $fields]);
    }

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

        $endpoint = $settings->getProviderEndpointUrl();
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
