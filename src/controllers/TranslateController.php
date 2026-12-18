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

        // With a target site the button translates one site at a time and
        // waits for each to be saved, so it can show progress until the whole
        // run is done. One site (translate + Craft save) stays well under the
        // timeouts; all sites in one request didn't.
        $targetSiteId = Craft::$app->getRequest()->getBodyParam('siteId');

        if ($targetSiteId) {
            $targetSite = Craft::$app->getSites()->getSiteById((int) $targetSiteId);

            if (!$targetSite || !$settings->isTargetLanguage($targetSite->language)) {
                return $this->asFailure('This language is not enabled for translation - check the plugin settings.');
            }
        }

        $payload = [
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
        ];

        if ($targetSiteId) {
            $payload['wait'] = true;
            $payload['targetSiteIds'] = [(int) $targetSiteId];
            @set_time_limit(150);
        }

        // The call below can take up to two minutes. PHP locks the session
        // for as long as a request holds it, so without this every other CP
        // request of this user (autosave, save, ...) would wait for it.
        Craft::$app->getSession()->close();

        try {
            $response = Craft::createGuzzleClient()->post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'x-token' => $token,
                ],
                'json' => $payload,
                'timeout' => $targetSiteId ? 120 : 30,
            ]);
        } catch (Throwable $e) {
            return $this->asFailure('Translate request failed: ' . $e->getMessage());
        }

        if (!$targetSiteId) {
            return $this->asSuccess('Translation triggered.');
        }

        $body = json_decode((string) $response->getBody(), true);
        $results = is_array($body['results'] ?? null) ? $body['results'] : null;

        // An older craft-translate ignores `wait`/`targetSiteIds` and has
        // already translated every site in this one request - tell the
        // button to stop instead of re-running the whole thing per site.
        if ($results === null) {
            return $this->asSuccess('Translation finished.', ['complete' => true]);
        }

        foreach ($results as $result) {
            if (empty($result['ok'])) {
                return $this->asFailure($result['error'] ?? 'Translation failed.');
            }
        }

        return $this->asSuccess('Translation saved.', ['skipped' => $this->skippedFieldMessages($results)]);
    }

    /**
     * craft-translate leaves out a field whose translation is longer than
     * the field allows (e.g. a Meta Title over its character limit) instead
     * of failing the whole save - the editor has to fill those in by hand.
     *
     * @return string[]
     */
    private function skippedFieldMessages(array $results): array
    {
        $messages = [];

        foreach ($results as $result) {
            $site = Craft::$app->getSites()->getSiteById((int) ($result['siteId'] ?? 0));

            foreach ($result['skippedFields'] ?? [] as $skipped) {
                $handle = (string) ($skipped['field'] ?? '');
                $field = $handle !== '' ? Craft::$app->getFields()->getFieldByHandle($handle) : null;

                $messages[] = Craft::t('translate', '{field} ({site}) not translated: the translation is too long ({length}/{max} characters). Please add it by hand.', [
                    'field' => $field?->name ?? $handle,
                    'site' => $site?->name ?? ($result['locale'] ?? ''),
                    'length' => (int) ($skipped['length'] ?? 0),
                    'max' => (int) ($skipped['maxLength'] ?? 0),
                ]);
            }
        }

        return $messages;
    }
}
