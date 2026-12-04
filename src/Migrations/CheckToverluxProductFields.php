<?php
namespace WaldorfshopTranslations\Migrations;

use Plenty\Modules\Plugin\PluginSet\Contracts\PluginSetRepositoryContract;
use Plenty\Plugin\Log\Loggable;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;

/** One-off integration test on the unlinked translation set. No article, tag or job writes. */
class CheckToverluxProductFields
{
    use Loggable;

    public function run(PluginSetRepositoryContract $sets, Gateway $gateway, HttpClient $http)
    {
        if ((int)$sets->getCurrentPluginSetId() !== 448 ||
            (int)$http->option('pilotItemId', '0') !== 42990365 ||
            (int)$http->option('automaticEnabled', '1') !== 0 ||
            (int)$http->option('writesAllowed', '1') !== 0) {
            throw new \RuntimeException('Toverlux-Test erfordert Set 448, Pilot 42990365, Automatik aus und Vorschau.');
        }
        try {
            $this->check($gateway, $http);
        } catch (\Throwable $e) {
            $issue = TranslationIssue::details($e);
            $this->getLogger('ToverluxSet448')->error('Pilotprüfung angehalten', ['issue'=>$issue]);
            throw $e;
        }
    }

    private function check(Gateway $gateway, HttpClient $http): void
    {
        $expected = [
            26=>'exklusive Kooperation mit Waldorfkind',
            27=>'vier unterschiedliche Weihnachtsmotive',
            28=>'passend für Lampe und Rahmen',
        ];
        $samples = [];
        foreach ($gateway->toverluxTestBulletPoints() as $field=>$text) {
            $parts = explode(':', $field);
            $property = (int)$parts[2];
            if ((int)$parts[1] !== 39643) { continue; }
            if (!isset($expected[$property]) || trim($text) !== $expected[$property]) {
                throw new \RuntimeException('Unerwarteter deutscher Stichpunkt: ' . $property);
            }
            $samples['bullet-' . $property] = $text;
        }
        if (count($samples) !== 3) {
            throw new \RuntimeException('Drei deutsche Stichpunkte erwartet.');
        }
        $settings = $gateway->preflight($http->settings());
        if (!isset($settings['targets']['en'])) { throw new \RuntimeException('Englisch ist im Testset deaktiviert.'); }
        $options = ['source_lang'=>'DE', 'target_lang'=>$settings['targets']['en'],
            'preserve_formatting'=>true, 'context'=>$settings['context'] . "\nToverlux & Waldorfkind - Weihnachts-Set"];
        if (!empty($settings['formality']['en'])) { $options['formality'] = 'prefer_less'; }
        if (!empty($settings['policy']['glossary_id'])) { $options['glossary_id'] = $settings['policy']['glossary_id']; }
        foreach ($samples as $field=>$source) { $this->translate($gateway, $options, $field, $source); }
        $rows = $gateway->texts(['item_id'=>42990365, 'variation_id'=>39643]);
        foreach (($rows['de']['_extra'] ?? []) as $field=>$source) {
            if (strpos($field, 'imageAlt:') === 0) {
                $this->translate($gateway, $options, $field, $source);
                return;
            }
        }
        throw new \RuntimeException('Kein deutscher Bild-Alt-Text gefunden.');
    }

    private function translate(Gateway $gateway, array $options, string $field, string $source): void
    {
        if (TranslationEngine::characters($source) > 1000) { throw new \RuntimeException('Testtext zu lang.'); }
        $gateway->checkTranslationBudget($source);
        $result = $gateway->translateWithUsage($source, $options);
        TranslationEngine::validate($source, $result['text'], $field);
        if ($source === $result['text']) { throw new \RuntimeException('Unveränderte Übersetzung für ' . $field); }
        // The shop retains plugin diagnostics at error level. This event denotes a passing field.
        $this->getLogger('ToverluxSet448')->error('Vorschautest bestanden', [
            'item_id'=>42990365, 'field'=>$field, 'source'=>$source, 'translation'=>$result['text'],
        ]);
    }
}
