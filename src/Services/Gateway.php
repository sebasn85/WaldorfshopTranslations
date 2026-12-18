<?php
namespace WaldorfshopTranslations\Services;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\ProcessingPause;
use WaldorfshopTranslations\Core\TranslationIssue;

class Gateway
{
    private $lastBilledCharacters = null;
    private $http;
    private $propertyValues;
    private $imageNames;
    private $extraFields = [];
    private $snapshotItem = 0;
    private const BULLET_PROPERTIES = [26, 27, 28];
    public function __construct(HttpClient $http, $propertyValues = null, $imageNames = null)
    { $this->http = $http; $this->propertyValues = $propertyValues; $this->imageNames = $imageNames; }
    private function rows($response): array
    {
        if (!is_array($response)) { throw new TranslationIssue('gateway', 'Unerwartete API-Liste.'); }
        $rows = isset($response['entries']) ? $response['entries'] : $response;
        if (!is_array($rows) || ($rows && array_keys($rows) !== range(0, count($rows) - 1))) { throw new TranslationIssue('gateway', 'Unerwartetes Listenformat.'); }
        foreach ($rows as $row) { if (!is_array($row)) { throw new TranslationIssue('gateway', 'Unerwarteter Datensatz.'); } }
        return $rows;
    }
    private function pages(string $path, array $query = []): array
    {
        $all = []; $seen = [];
        for ($page = 1; $page <= 100; $page++) {
            $r = $this->http->request('plenty', 'GET', $path, [], array_merge($query, ['page' => $page, 'itemsPerPage' => 100]));
            $rows = $this->rows($r); $hash = TranslationEngine::hash($rows);
            if ($rows && isset($seen[$hash])) { throw new TranslationIssue('gateway', 'Wiederholte API-Seite.'); }
            $seen[$hash] = true; $all = array_merge($all, $rows);
            if (!isset($r['entries']) || !$rows || ($r['isLastPage'] ?? false) === true || (isset($r['lastPageNumber']) && $page >= (int)$r['lastPageNumber'])) { return $all; }
            if (!isset($r['isLastPage']) && !isset($r['lastPageNumber'])) { throw new TranslationIssue('gateway', 'Pagination fehlt.'); }
        }
        throw new TranslationIssue('gateway', 'API-Seitenlimit erreicht.');
    }
    public function triggerIds(): array
    {
        $tag = $this->http->settings()['ready_tag_id'];
        $ids = [];
        foreach ($this->pages('/rest/tags/relationships', ['tagId' => $tag, 'tagType' => 'variation']) as $r) {
            $type = $r['tagType'] ?? ($r['type'] ?? ''); $value = $r['relationshipValue'] ?? ($r['value'] ?? 0);
            if (isset($r['type'], $r['tagType']) && $r['type'] !== $r['tagType']) { throw new TranslationIssue('gateway', 'Widersprüchliche Tag-Antwort.'); }
            if (isset($r['value'], $r['relationshipValue']) && (string)$r['value'] !== (string)$r['relationshipValue']) { throw new TranslationIssue('gateway', 'Widersprüchliche Tag-Antwort.'); }
            if ((int)($r['tagId'] ?? 0) !== $tag || $type !== 'variation' || (int)$value <= 0) { throw new TranslationIssue('gateway', 'Tag-Filter passt nicht.'); }
            $ids[(int)$value] = true;
        }
        return $ids;
    }
    public function candidates(): array
    {
        $tag = $this->http->settings()['ready_tag_id'];
        $tagged = $this->triggerIds(); $groups = [];
        if (!$tagged) { return []; }
        // The variation endpoint also returns inherited tags: intersect direct links.
        foreach ($this->pages('/rest/items/variations', ['variationTagId' => $tag]) as $r) {
            $id = (int)($r['id'] ?? 0); $item = (int)($r['itemId'] ?? 0);
            if (!isset($tagged[$id])) { continue; }
            if ($item <= 0) { throw new TranslationIssue('gateway', 'Variante ohne Artikel-ID.'); }
            if (!isset($groups[$item])) { $groups[$item] = ['item_id' => $item, 'variation_id' => $id, 'tagged_variation_ids' => [], 'ready_tag_id' => $tag]; }
            $groups[$item]['tagged_variation_ids'][] = $id;
        }
        ksort($groups); return array_values($groups);
    }
    public function texts(array $candidate): array
    {
        $path = '/rest/items/' . (int)$candidate['item_id'] . '/variations/' . (int)$candidate['variation_id'] . '/descriptions';
        $result = [];
        foreach ($this->pages($path) as $row) {
            $lang = strtolower((string)($row['lang'] ?? ''));
            if (!$lang || isset($result[$lang]) || (int)($row['itemId'] ?? 0) !== (int)$candidate['item_id']) { throw new TranslationIssue('gateway', 'Artikeltext-Zuordnung ungültig.'); }
            $result[$lang] = $row;
        }
        $item = (int)$candidate['item_id'];
        $this->extraFields = [];
        $this->snapshotItem = 0;
        $this->readBulletPoints($item, $result);
        $this->readImageAlternates($item, $result);
        $this->snapshotItem = $item;
        return $result;
    }

    private function readBulletPoints(int $item, array &$result): void
    {
        // Read explicit owners, including the main variation for inherited bullet points.
        foreach ($this->pages('/rest/items/' . $item . '/variations') as $variation) {
            $variationId = (int)($variation['id'] ?? 0);
            if ($variationId <= 0 || (int)($variation['itemId'] ?? 0) !== $item) {
                throw new TranslationIssue('gateway', 'Varianten-Zuordnung für Bulletpoints ungültig.');
            }
            $query = ['targetId'=>$variationId, 'type'=>'item', 'with'=>'values'];
            foreach ($this->pages('/rest/v2/properties/relations', $query) as $relation) {
                if ((int)($relation['targetId'] ?? 0) !== $variationId || ($relation['type'] ?? '') !== 'item') {
                    throw new TranslationIssue('gateway', 'Eigenschaft gehört zu einer anderen Variante.');
                }
                $property = (int)($relation['propertyId'] ?? 0);
                if (!in_array($property, self::BULLET_PROPERTIES, true) || (int)($relation['groupId'] ?? 0) !== 8) { continue; }
                $id = (int)($relation['id'] ?? 0);
                if ($id <= 0 || !isset($relation['values'])) {
                    throw new TranslationIssue('gateway', 'Textwerte der Bulletpoint-Verknüpfung fehlen.');
                }
                $this->recordExtra($result, 'bullet:' . $variationId . ':' . $property . ':' . $id,
                    $id, $this->rows($relation['values']), false);
            }
        }
    }

    private function readImageAlternates(int $item, array &$result): void
    {
        $path = '/rest/items/' . $item . '/images';
        foreach ($this->pages($path) as $image) {
            $id = (int)($image['id'] ?? 0);
            if ($id <= 0 || (int)($image['itemId'] ?? 0) !== $item) {
                throw new TranslationIssue('gateway', 'Artikelbild-Zuordnung ungültig.');
            }
            $names = isset($image['names']) ? $this->rows($image['names']) : $this->pages($path . '/' . $id . '/names');
            $field = 'imageAlt:' . $id;
            $this->recordExtra($result, $field, $id, $names, true);
            if (isset($this->extraFields[$field])) {
                $createName = (string)($result['de']['name'] ?? '');
                foreach ($names as $nameRow) {
                    if (strtolower((string)($nameRow['lang'] ?? '')) === 'de' &&
                        is_string($nameRow['name'] ?? null) && trim($nameRow['name']) !== '') { $createName = $nameRow['name']; break; }
                }
                $this->extraFields[$field]['create_name'] = $createName;
            }
        }
    }

    private function recordExtra(array &$result, string $field, int $owner, array $values, bool $isImage): void
    {
        $localized = [];
        $ids = [];
        foreach ($values as $row) {
            $lang = strtolower((string)($row['lang'] ?? ''));
            $ownerKey = $isImage ? 'imageId' : 'relationId';
            if (!$lang || isset($ids[$lang]) || (int)($row[$ownerKey] ?? 0) !== $owner) {
                throw new TranslationIssue('gateway', 'Sprachzuordnung für Bulletpoint oder Alt-Text ungültig.');
            }
            $ids[$lang] = $isImage ? $owner : (int)($row['id'] ?? 0);
            if ($ids[$lang] <= 0) { throw new TranslationIssue('gateway', 'Eigenschaftswert ohne ID.'); }
            $value = $row[$isImage ? 'alternate' : 'value'] ?? '';
            if (!is_string($value)) { throw new TranslationIssue('gateway', 'Unerwartetes Textformat.'); }
            $localized[$lang] = $value;
        }
        // Never invent an alt text or remove a locale when the German field is empty.
        if (TranslationEngine::blank($localized['de'] ?? '')) { return; }
        if (isset($this->extraFields[$field])) { throw new TranslationIssue('gateway', 'Doppelte Textzuordnung.'); }
        $this->extraFields[$field] = ['image'=>$isImage, 'owner'=>$owner, 'ids'=>$ids];
        foreach ($localized as $lang => $text) {
            if (!isset($result[$lang])) { $result[$lang] = ['_extra_only'=>true]; }
            $result[$lang]['_extra'][$field] = $text;
        }
    }

    public function writeTexts(array $candidate, string $lang, array $changes, bool $exists): void
    {
        $item = (int)$candidate['item_id'];
        $article = array_intersect_key($changes, array_flip(TranslationEngine::FIELDS));
        $extra = array_diff_key($changes, $article);
        if (!isset($this->http->settings()['targets'][$lang]) ||
            ($extra && ($this->snapshotItem !== $item || array_diff_key($extra, $this->extraFields)))) {
            throw new TranslationIssue('gateway', 'Nicht freigegebene Textänderung.');
        }
        if ($article) {
            $path = '/rest/items/' . $item . '/variations/' . (int)$candidate['variation_id'] . '/descriptions' . ($exists ? '/' . $lang : '');
            $this->http->request('plenty', $exists ? 'PUT' : 'POST', $path, array_merge(['itemId'=>$item, 'lang'=>$lang], $article));
        }
        foreach ($extra as $field => $text) {
            $entry = $this->extraFields[$field];
            $rowId = $entry['ids'][$lang] ?? null;
            if ($entry['image']) {
                $body = ['imageId'=>$entry['owner'], 'lang'=>$lang, 'alternate'=>$text];
                if (!$rowId) {
                    $name = $entry['create_name'] ?? '';
                    if (trim($name) === '') { throw new TranslationIssue('missing_image_name', 'Bildname für neuen Spracheintrag fehlt.'); }
                    TranslationEngine::checkMarkup($name);
                    $body['name'] = $name;
                }
                if ($this->imageNames === null) {
                    $this->imageNames = pluginApp(\Plenty\Modules\Item\ItemImage\Contracts\ItemImageNameRepositoryContract::class);
                }
                // Existing localized image titles are never part of an update.
                if ($rowId) { $this->imageNames->update($body, (int)$entry['owner'], $lang); }
                else { $this->imageNames->create($body); }
            } else {
                $body = ['relationId'=>$entry['owner'], 'lang'=>$lang, 'value'=>$text];
                if ($this->propertyValues === null) {
                    $this->propertyValues = pluginApp(\Plenty\Modules\Property\V2\Contracts\PropertyRelationValueRepositoryContract::class);
                }
                // The official property repository handles language-specific text
                // values; the snapshot above still limits property, owner and locale.
                if ($rowId) { $this->propertyValues->update((int)$rowId, $body); }
                else { $this->propertyValues->create($body); }
            }
        }
    }
    private function hasTag(int $variation, int $tag): bool
    {
        foreach ($this->pages('/rest/tags/relationships', ['tagId' => $tag, 'tagType' => 'variation']) as $r) {
            if ((int)($r['tagId'] ?? 0) !== $tag || ($r['tagType'] ?? ($r['type'] ?? '')) !== 'variation') { throw new TranslationIssue('gateway', 'Tag-Prüfung ungültig.'); }
            if ((int)($r['relationshipValue'] ?? ($r['value'] ?? 0)) === $variation) { return true; }
        }
        return false;
    }
    public function hasAnyTrigger(array $candidate): bool
    {
        foreach ($candidate['tagged_variation_ids'] as $id) { if ($this->hasTag($id, $this->http->settings()['ready_tag_id'])) { return true; } }
        return false;
    }
    public function addReviewTag(int $variation): void
    {
        $tag = $this->http->settings()['review_tag_id'];
        if (!$this->hasTag($variation, $tag)) { $this->http->request('plenty', 'POST', '/rest/tags/relationships', ['tagId' => $tag, 'tagType' => 'variation', 'relationshipValue' => $variation]); }
        if (!$this->hasTag($variation, $tag)) { throw new TranslationIssue('gateway', 'Prüftag nicht gespeichert.'); }
    }
    public function removeTrigger(int $variation): void
    {
        $tag = $this->http->settings()['ready_tag_id'];
        if ($this->hasTag($variation, $tag)) { $this->http->request('plenty', 'DELETE', '/rest/tags/relationships/' . $variation . '/variation/' . $tag); }
        if ($this->hasTag($variation, $tag)) { throw new TranslationIssue('gateway', 'Auslöser-Tag nicht entfernt.'); }
    }
    public function preflight(array $settings): array
    {
        // Read-only checks complete before any paid translation or article/tag mutation.
        foreach ([$settings['ready_tag_id'], $settings['review_tag_id']] as $id) {
            $tag = $this->http->request('plenty', 'GET', '/rest/tags/' . $id, [], ['with'=>'availabilities']);
            $variation = false;
            foreach (($tag['availabilities'] ?? []) as $availability) {
                if ((int)($availability['tagId'] ?? 0) === $id && ($availability['tagType'] ?? ($availability['type'] ?? '')) === 'variation') { $variation = true; }
            }
            if ((int)($tag['id'] ?? 0) !== $id || !$variation) { throw new TranslationIssue('gateway', 'Tag fehlt oder ist nicht für Varianten freigegeben: ' . $id); }
        }
        $languages = $this->http->request('deepl', 'GET', '/v3/languages', [], ['resource'=>'translate_text']);
        $byCode = [];
        foreach ($this->rows($languages) as $language) { $byCode[strtoupper($language['lang'] ?? '')] = $language; }
        if (empty($byCode['DE']['usable_as_source'])) { throw new TranslationIssue('gateway', 'DeepL unterstützt Deutsch nicht als Quelle.'); }
        $hashes = []; $features = [];
        foreach ($settings['targets'] as $lang => $code) {
            $target = $byCode[$code] ?? [];
            if (empty($target['usable_as_target']) || !isset($target['features']['tag_handling'], $byCode['DE']['features']['tag_handling'])) { throw new TranslationIssue('gateway', 'Zielsprache oder HTML-Übersetzung bei DeepL nicht verfügbar: ' . $lang); }
            $features[$lang] = isset($target['features']['formality']);
            if ($settings['policy']['glossary_id'] !== '') {
                if (!isset($target['features']['glossary'], $byCode['DE']['features']['glossary'])) { throw new TranslationIssue('gateway', 'Glossar für Zielsprache nicht verfügbar: ' . $lang); }
                $base = strtolower(explode('-', $code)[0]);
                $response = $this->http->request('deepl', 'GET', '/v3/glossaries/' . $settings['policy']['glossary_id'] . '/entries', [], ['source_lang'=>'de','target_lang'=>$base]);
                $matches = [];
                foreach (($response['dictionaries'] ?? []) as $d) {
                    if (strtolower($d['source_lang'] ?? '') === 'de' && strtolower($d['target_lang'] ?? '') === $base) { $matches[] = $d; }
                }
                if (count($matches) !== 1 || trim($matches[0]['entries'] ?? '') === '') { throw new TranslationIssue('gateway', 'Glossar enthält kein eindeutiges Wörterbuch DE nach ' . $base); }
                $hashes[$lang] = TranslationEngine::hash($this->pairs($matches[0]['entries']));
            }
        }
        $settings['policy']['glossary_hash'] = TranslationEngine::hash($hashes);
        $settings['policy']['context_hash'] = TranslationEngine::hash($settings['context']);
        $settings['formality'] = $features;
        return $settings;
    }
    // Compatibility hook: runtime preflight has already verified the selected dictionaries.
    public function verifyGlossary(): void {}
    private function pairs(string $tsv): array
    {
        $pairs = [];
        foreach (explode("\n", trim($tsv)) as $line) {
            $pair = explode("\t", rtrim($line, "\r"));
            if (count($pair) !== 2 || isset($pairs[$pair[0]])) { throw new TranslationIssue('gateway', 'Ungültiges Glossar.'); }
            $pairs[$pair[0]] = $pair[1];
        }
        ksort($pairs); return $pairs;
    }
    public function checkTranslationBudget(string $source): void
    {
        $usage = $this->http->request('deepl', 'GET', '/v2/usage');
        if (!is_int($usage['character_count'] ?? null) || $usage['character_count'] < 0) {
            throw new ProcessingPause('service', 'DeepL-Verbrauch konnte nicht sicher gelesen werden.');
        }
        $limit = $this->http->settings()['monthly_characters'];
        if (is_int($usage['character_limit'] ?? null)) { $limit = min($limit, $usage['character_limit']); }
        if ($usage['character_count'] + TranslationEngine::characters($source) > $limit) {
            throw new ProcessingPause('budget', 'Zeichenlimit im DeepL-Abrechnungszeitraum erreicht.');
        }
    }
    public function translateWithUsage(string $source, array $options): array
    {
        $this->lastBilledCharacters = null;
        $text = $this->translate($source, $options);
        return ['text'=>$text, 'billed_characters'=>$this->lastBilledCharacters];
    }
    public function translate(string $source, array $options): string
    {
        $response = $this->http->request('deepl', 'POST', '/v2/translate', array_merge(['text' => [$source], 'show_billed_characters'=>true], $options));
        if (count($response['translations'] ?? []) !== 1 || !is_string($response['translations'][0]['text'] ?? null)) { throw new TranslationIssue('gateway', 'Ungültige DeepL-Antwort.'); }
        $billed = $response['translations'][0]['billed_characters'] ?? null;
        $this->lastBilledCharacters = is_int($billed) && $billed >= 0 ? $billed : null;
        return $response['translations'][0]['text'];
    }
}
