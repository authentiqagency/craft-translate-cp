<?php

namespace authentiqagency\translate;

use authentiqagency\translate\models\Settings;
use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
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

            // Every other site this entry exists in - the button translates
            // them one by one so it can show progress until the last is saved.
            $targetSites = [];

            foreach (ElementHelper::supportedSitesForElement($entry) as $siteInfo) {
                $site = Craft::$app->getSites()->getSiteById($siteInfo['siteId']);

                if ($site && $site->id !== $entry->siteId) {
                    $targetSites[] = ['id' => $site->id, 'name' => $site->name];
                }
            }

            $targetSitesJson = Json::encode($targetSites);
            $messages = Json::encode([
                'translating' => Craft::t('translate', 'Translating {site} ({current}/{total})'),
                'finished' => Craft::t('translate', 'Translation finished: {sites}. Reload the page to see the changes.'),
                'failed' => Craft::t('translate', 'Translation failed for {sites}'),
            ]);

            $view->registerJs(<<<JS
(function() {
    var btn = document.getElementById('translate-now-btn');
    if (!btn) return;
    var label = btn.querySelector('.label');
    var spinner = btn.querySelector('.spinner');
    var originalLabel = label.textContent;
    var sites = {$targetSitesJson};
    var messages = {$messages};

    var format = function(template, params) {
        return template.replace(/\{(\w+)\}/g, function(match, key) {
            return params[key] !== undefined ? params[key] : match;
        });
    };

    btn.addEventListener('click', async function(e) {
        e.preventDefault();
        if (btn.disabled) return;
        btn.disabled = true;
        spinner.style.display = 'inline-flex';

        var done = [];
        var failed = [];
        var skipped = [];

        for (var i = 0; i < sites.length; i++) {
            var site = sites[i];
            label.textContent = format(messages.translating, { site: site.name, current: i + 1, total: sites.length });

            try {
                var response = await Craft.sendActionRequest('POST', 'translate/translate/trigger', {
                    data: { entryId: {$entryId}, siteId: site.id }
                });
                done.push(site.name);
                if (response.data && Array.isArray(response.data.skipped)) {
                    skipped = skipped.concat(response.data.skipped);
                }
                if (response.data && response.data.complete) {
                    done = sites.map(function(s) { return s.name; });
                    break;
                }
            } catch (error) {
                var message = (error.response && error.response.data && error.response.data.message) || 'Translation failed.';
                failed.push(site.name + ': ' + message);
            }
        }

        spinner.style.display = 'none';
        label.textContent = originalLabel;
        btn.disabled = false;

        if (failed.length) {
            Craft.cp.displayError(format(messages.failed, { sites: failed.join('; ') }));
        }
        if (done.length) {
            Craft.cp.displaySuccess(format(messages.finished, { sites: done.join(', ') }));
        }
        // Saved, but these fields were too long to fit - shown as errors so
        // they stay on screen until dismissed instead of fading out.
        skipped.forEach(function(message) {
            Craft.cp.displayError(message);
        });
    });
})();
JS);

            $event->html .= $view->renderString(<<<TWIG
                <button type="button" id="translate-now-btn" class="btn">
                    <div class="inline-flex" style="align-items: center; gap: 8px;">
                        <div class="label">{{ "Translate now"|t('translate') }}</div>
                        {# Craft hides any .spinner inside a .btn that isn't .loading
                           (which would also hide the label), so this one is shown
                           and hidden via an inline display style instead. #}
                        <div class="spinner" style="display: none; --size: 14px; width: 14px; height: 14px;">
                            <span class="visually-hidden">{{ "Loading"|t('app') }}</span>
                        </div>
                    </div>
                </button>
                TWIG
            );
        });
    }
}
