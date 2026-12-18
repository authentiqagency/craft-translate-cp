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
use craft\helpers\StringHelper;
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

            // Every other site this entry exists in, limited to the target
            // languages from the settings (none set = all) - the button
            // translates them one by one so it can show progress until the
            // last is saved.
            $targetSites = [];

            foreach (ElementHelper::supportedSitesForElement($entry) as $siteInfo) {
                $site = Craft::$app->getSites()->getSiteById($siteInfo['siteId']);

                if ($site && $site->id !== $entry->siteId && $settings->isTargetLanguage($site->language)) {
                    $targetSites[] = ['id' => $site->id, 'name' => $site->name];
                }
            }

            if ($targetSites === []) {
                return;
            }

            $messages = Json::encode([
                'translating' => Craft::t('translate', 'Translating {site} ({current}/{total})'),
                'finished' => Craft::t('translate', 'Translation finished: {sites}. Reload the page to see the changes.'),
                'failed' => Craft::t('translate', 'Translation failed for {sites}'),
            ]);

            // Bound once per page via event delegation. The entry id and its
            // target sites are read from the clicked button group, not from
            // this closure: the same page can show several editors (an entry
            // opened in a slideout on top of another one), and Craft moves the
            // disclosure menu to the end of <body>.
            $view->registerJs(<<<JS
(function() {
    if (window.translateNowBound) return;
    window.translateNowBound = true;

    var messages = {$messages};

    var format = function(template, params) {
        return template.replace(/\{(\w+)\}/g, function(match, key) {
            return params[key] !== undefined ? params[key] : match;
        });
    };

    var setBusy = function(group, busy) {
        group.setAttribute('data-busy', busy ? '1' : '');
        var btn = group.querySelector('.translate-now-btn');
        var menuBtn = group.querySelector('.menubtn');
        btn.disabled = busy;
        if (menuBtn) menuBtn.disabled = busy;
        btn.querySelector('.spinner').style.display = busy ? 'inline-flex' : 'none';
        if (!busy) btn.querySelector('.label').textContent = btn.getAttribute('data-label');
    };

    var translate = async function(group, sites) {
        if (group.getAttribute('data-busy') === '1' || !sites.length) return;
        var entryId = Number(group.getAttribute('data-entry-id'));
        var label = group.querySelector('.translate-now-btn .label');
        setBusy(group, true);

        var done = [];
        var failed = [];
        var skipped = [];

        for (var i = 0; i < sites.length; i++) {
            var site = sites[i];
            label.textContent = format(messages.translating, { site: site.name, current: i + 1, total: sites.length });

            try {
                var response = await Craft.sendActionRequest('POST', 'translate/translate/trigger', {
                    data: { entryId: entryId, siteId: site.id }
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

        setBusy(group, false);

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
    };

    var sitesOf = function(group) {
        try {
            return JSON.parse(group.getAttribute('data-sites')) || [];
        } catch (e) {
            return [];
        }
    };

    // Capture phase, so Craft's own menu handling can't swallow the click
    document.addEventListener('click', function(e) {
        var target = e.target instanceof Element ? e.target : null;
        if (!target) return;

        // Main button: every target language, as before
        var btn = target.closest('.translate-now-btn');
        if (btn) {
            e.preventDefault();
            var group = btn.closest('.translate-now');
            translate(group, sitesOf(group));
            return;
        }

        // Menu item: one language only. The menu lives at the end of <body>,
        // so it names its button group by id.
        var item = target.closest('[data-translate-site-id]');
        if (item) {
            e.preventDefault();
            var menu = item.closest('[data-translate-group]');
            var group = menu && document.getElementById(menu.getAttribute('data-translate-group'));
            if (!group) return;
            var menuBtn = group.querySelector('.menubtn');
            var disclosure = menuBtn && window.jQuery ? jQuery(menuBtn).data('disclosureMenu') : null;
            if (disclosure) disclosure.hide();
            var siteId = Number(item.getAttribute('data-translate-site-id'));
            translate(group, sitesOf(group).filter(function(s) { return s.id === siteId; }));
        }
    }, true);
})();
JS);

            // Unique per render, so two editors on one page never share ids
            $groupId = 'translate-now-' . $entryId . '-' . StringHelper::randomString(6);

            $event->html .= $view->renderString(<<<TWIG
                <div id="{{ groupId }}" class="btngroup translate-now" data-entry-id="{{ entryId }}" data-sites="{{ sites|json_encode|e('html_attr') }}">
                    <button type="button" class="btn translate-now-btn" data-label="{{ "Translate now"|t('translate') }}">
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
                    {% if sites|length > 1 %}
                        <button type="button" class="btn menubtn" aria-controls="{{ groupId }}-menu" data-disclosure-trigger aria-label="{{ 'Translate into one language'|t('translate') }}" title="{{ 'Translate into one language'|t('translate') }}"></button>
                        <div id="{{ groupId }}-menu" class="menu menu--disclosure" data-translate-group="{{ groupId }}">
                            <ul>
                                {% for site in sites %}
                                    <li>
                                        <button type="button" class="menu-item" data-translate-site-id="{{ site.id }}">
                                            {{ 'Only {site}'|t('translate', {site: site.name}) }}
                                        </button>
                                    </li>
                                {% endfor %}
                            </ul>
                        </div>
                    {% endif %}
                </div>
                TWIG,
                ['sites' => $targetSites, 'entryId' => $entryId, 'groupId' => $groupId]
            );
        });
    }
}
