<?php
namespace WaldorfshopTranslations\Migrations;

use Plenty\Modules\Plugin\PluginSet\Contracts\PluginSetRepositoryContract;
use Plenty\Plugin\Log\Loggable;
use WaldorfshopTranslations\Core\TranslationEngine;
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
        $candidate = ['item_id'=>42990365, 'variation_id'=>39643];
        $rows = $gateway->texts($candidate);
        $expected = [
            26=>'exklusive Kooperation mit Waldorfkind',
            27=>'vier unterschiedliche Weihnachtsmotive',
            28=>'passend für Lampe und Rahmen',
        ];
        $samples = [];
        foreach (($rows['de']['_extra'] ?? []) as $field=>$text) {
            $parts = explode(':', $field);
            if ($parts[0] === 'bullet' && (int)$parts[1] === 39643) {
                $property = (int)$parts[2];
                if (!isset($expected[$property]) || trim($text) !== $expected[$property]) {
                    throw new \RuntimeException('Unerwarteter deutscher Stichpunkt: ' . $property);
                }
                $samples['bullet-' . $property] = $text;
            } elseif ($parts[0] === 'imageAlt' && !isset($samples['image-alt'])) {
                $samples['image-alt'] = $text;
            }
        }
        if (count($samples) !== 4) {
            throw new \RuntimeException('Toverlux-Quelldaten unvollständig. Gefunden: ' . implode(', ', array_keys($samples)));
        }

        $settings = $gateway->preflight($http->settings());
        if (!isset($settings['targets']['en'])) { throw new \RuntimeException('Englisch ist im Testset deaktiviert.'); }
        $options = ['source_lang'=>'DE', 'target_lang'=>$settings['targets']['en'],
            'preserve_formatting'=>true, 'context'=>$settings['context'] . "\n" . $rows['de']['name']];
        if (!empty($settings['formality']['en'])) { $options['formality'] = 'prefer_less'; }
        if (!empty($settings['policy']['glossary_id'])) { $options['glossary_id'] = $settings['policy']['glossary_id']; }
        $results = [];
        foreach ($samples as $field=>$source) {
            if (TranslationEngine::characters($source) > 1000) { throw new \RuntimeException('Testtext zu lang.'); }
            $gateway->checkTranslationBudget($source);
            $result = $gateway->translateWithUsage($source, $options);
            TranslationEngine::validate($source, $result['text'], $field);
            if ($source === $result['text']) { throw new \RuntimeException('Unveränderte Übersetzung für ' . $field); }
            $results[$field] = $result['text'];
        }
        $this->getLogger('ToverluxSet448')->warning('Vier englische Testübersetzungen geprüft', ['item_id'=>42990365, 'results'=>$results]);
    }
}
