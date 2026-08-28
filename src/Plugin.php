<?php

namespace authentiqagency\translate;

use authentiqagency\translate\models\Settings;
use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use yii\base\Event;

/**
 * Adds a "Translate now" button to the entry edit page, which manually
 * re-triggers a craft-translate translation run for that entry even when
 * its content hasn't changed - bypassing craft-translate's
 * unchanged-content guard via `force: true`. Which translation provider
 * (DeepL, Claude, Azure, ...) is used is configurable in the plugin
 * settings - see Settings::PROVIDERS.
 *
 * Shown for every section except those listed in the "Excluded Sections"
 * setting. craft-translate itself additionally requires the section/entry
 * type to have Save permission in the Craft GraphQL schema - sections
 * without it will show the button but fail gracefully when clicked.
 */
class Plugin extends BasePlugin
{
    public bool $hasCpSettings = true;

    public function init(): void
    {
        parent::init();

        $this->controllerNamespace = 'authentiqagency\\translate\\controllers';

        Craft::$app->onInit(function () {
            $this->attachEventHandlers();
        });
    }

    protected function createSettingsModel(): ?Model
    {
        return Craft::createObject(Settings::class);
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('translate/settings', [
            'settings' => $this->getSettings(),
        ]);
    }

    private function attachEventHandlers(): void
    {
        Event::on(Entry::class, Entry::EVENT_DEFINE_ADDITIONAL_BUTTONS, function (DefineHtmlEvent $event) {
            /** @var Entry $entry */
            $entry = $event->sender;
            /** @var Settings $settings */
            $settings = $this->getSettings();

            if (
                $entry->getIsDraft() ||
                $entry->getIsRevision() ||
                !$entry->section ||
                in_array($entry->section->handle, $settings->excludedSections, true) ||
                $entry->site->language !== $settings->sourceLanguage
            ) {
                return;
            }

            $entryId = $entry->canonicalId ?: $entry->id;
            $view = Craft::$app->getView();

            $view->registerJs(<<<JS
(function() {
    var btn = document.getElementById('translate-now-btn');
    if (!btn) return;
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        btn.classList.add('loading');
        btn.disabled = true;
        Craft.sendActionRequest('POST', 'translate/translate/trigger', {
            data: { entryId: {$entryId} }
        }).then(function(response) {
            Craft.cp.displaySuccess((response.data && response.data.message) || 'Translation triggered.');
        }).catch(function(error) {
            Craft.cp.displayError((error.response && error.response.data && error.response.data.message) || 'Translation failed.');
        }).finally(function() {
            btn.classList.remove('loading');
            btn.disabled = false;
        });
    });
})();
JS);

            $event->html .= $view->renderString(<<<TWIG
                <button type="button" id="translate-now-btn" class="btn">
                    <div class="inline-flex">
                        <div class="label">{{ "Translate now"|t('translate') }}</div>
                    </div>
                    <div class="spinner spinner-absolute">
                        <span class="visually-hidden">{{ "Loading"|t('app') }}</span>
                    </div>
                </button>
                TWIG
            );
        });
    }
}
