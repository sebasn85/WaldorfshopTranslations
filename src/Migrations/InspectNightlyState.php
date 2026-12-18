<?php
namespace WaldorfshopTranslations\Migrations;

use Plenty\Plugin\Log\Loggable;
use Plenty\Modules\Plugin\Contracts\ConfigurationRepositoryContract;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\HttpClient;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\Runner;
use WaldorfshopTranslations\Core\TranslationIssue;

/** Temporary isolated-build diagnostic. No translation, state, article or tag writes. */
class InspectNightlyState
{
    use Loggable;
    private function kind($value): string
    {
        if (is_string($value)) { return 'string'; }
        if (is_int($value)) { return 'integer'; }
        if (is_array($value)) { return 'array'; }
        if ($value === true || $value === false) { return 'boolean'; }
        if ($value === null) { return 'null'; }
        return 'other';
    }
    private function pick($value, array $keys)
    {
        return is_array($value) ? array_intersect_key($value, array_fill_keys($keys, true)) : null;
    }
    private function flags($value, string $path = ''): array
    {
        if (!is_array($value)) { return []; }
        $out = [];
        foreach ($value as $key => $entry) {
            $next = $path . '/' . (string)$key;
            if (preg_match('/(?:^|[.\/])(automaticEnabled|writesAllowed)$/D', (string)$key)) {
                $out[] = ['path'=>$next, 'type'=>$this->kind($entry), 'value'=>in_array($entry, ['0','1',0,1,true,false,null], true) ? $entry : null];
            } elseif (is_array($entry)) {
                $out = array_merge($out, $this->flags($entry, $next));
            }
        }
        if (isset($value['key']) && preg_match('/(?:^|[.\/])(automaticEnabled|writesAllowed)$/D', (string)$value['key']) && array_key_exists('value', $value)) {
            $out[] = ['path'=>$path . '/' . $value['key'], 'type'=>$this->kind($value['value']), 'value'=>in_array($value['value'], ['0','1',0,1,true,false,null], true) ? $value['value'] : null];
        }
        return $out;
    }
    public function run(StateRepository $store, HttpClient $http, Gateway $gateway, ConfigurationRepositoryContract $configurations)
    {
        $report = ['probe'=>'nightly-read-only-2026-12-18', 'at'=>gmdate('c'), 'read_only'=>true, 'article_writes'=>0, 'paid_translation_requests'=>0];
        foreach (['automaticEnabled','writesAllowed'] as $key) {
            $value = $http->option($key, '0');
            $report['test_runtime_flags'][$key] = ['type'=>$this->kind($value), 'value'=>$value, 'passes_strict_enabled_check'=>$value === '1'];
        }
        try {
            $report['stored_live_set_450_flags'] = $this->flags($configurations->export(450, 123));
        } catch (\Throwable $error) { $report['configuration_export_issue'] = TranslationIssue::details($error); }
        foreach (['nightly-run','nightly-last-issue','global-lock','last-result','job:42989741','job:42988838','budget:' . gmdate('Y-m')] as $key) {
            try {
                $state = $store->get($key);
                $report['state'][$key] = $this->pick($state, ['day','status','total','cursor','complete','failed','review_required','skipped','cancelled','in_flight','last_issue','code','message','phase','started','at','kind','error','validation_error','conflicts','write_started','active_language','active_field','failure','characters','items','updated_at','policy_hash']);
                if ($key === 'job:42989741' && is_array($state)) {
                    $report['job_keys'] = array_keys($state);
                    $report['job_candidate'] = $this->pick($state['candidate'] ?? null, ['item_id','variation_id','tagged_variation_ids']);
                }
            } catch (\Throwable $error) { $report['state_issue'][$key] = TranslationIssue::details($error); }
        }
        try {
            $report['configuration_check'] = pluginApp(Runner::class)->configurationCheck();
        } catch (\Throwable $error) { $report['configuration_check_issue'] = TranslationIssue::details($error); }
        try {
            $candidates = $gateway->candidates();
            $report['triggered_articles'] = count($candidates);
            $report['article_is_candidate'] = false;
            foreach ($candidates as $candidate) {
                if ((int)$candidate['item_id'] === 42989741) {
                    $report['article_is_candidate'] = true;
                    $report['candidate'] = $this->pick($candidate, ['item_id','variation_id','tagged_variation_ids']);
                }
            }
        } catch (\Throwable $error) { $report['candidate_issue'] = TranslationIssue::details($error); }
        try {
            $review = pluginApp(Runner::class)->recoveryPreview(42989741);
            unset($review['review_token']);
            $report['recovery_preview'] = $review;
        } catch (\Throwable $error) { $report['recovery_preview_issue'] = TranslationIssue::details($error); }
        $this->getLogger('NightlyReadOnly20261218')->error('Read-only translation runtime diagnosis', ['report_json'=>json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}
