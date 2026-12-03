<?php

namespace Plugin\ChatwootSync\Commands;

use App\Models\User;
use App\Services\Plugin\PluginConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Plugin\ChatwootSync\Services\AttributeMapper;
use Plugin\ChatwootSync\Services\ChatwootClient;

/**
 * 把 Chatwoot 中现有的 contact 全部回填 Xboard 信息
 *
 * Usage:
 *   php artisan chatwoot:backfill
 *   php artisan chatwoot:backfill --dry-run
 *   php artisan chatwoot:backfill --only-with-email
 *   php artisan chatwoot:backfill --rate=300 --max-pages=20
 *
 * 容错：单个 contact 更新失败（含连接超时）只记一笔，继续跑下一个；
 * 列表某页取不到会重试，仍失败就跳过这一页。只有失败比例超过
 * --max-failure-rate（百分比），或连续失败达到 --max-consecutive-failures
 * （Chatwoot 基本是挂了，提前停）时，整次才以退出码 1 结束。
 */
class BackfillCommand extends Command
{
    /** 列表页取失败时的重试等待（秒） */
    private const PAGE_RETRY_DELAYS = [2, 5];

    protected $signature = 'chatwoot:backfill
                            {--dry-run : 仅模拟，不实际写入 Chatwoot}
                            {--only-with-email : 跳过没有 email 的 contact}
                            {--rate=200 : 每次 PATCH 后限速 ms（避免触发 Chatwoot 限流）}
                            {--max-pages=0 : 最多处理多少页（0 = 不限制）}
                            {--start-page=1 : 从第几页开始}
                            {--max-failure-rate=1 : 失败占比超过这个百分比才算整次失败（退出码 1）}
                            {--max-consecutive-failures=25 : 连续失败这么多个就提前停止并算失败}';

    protected $description = '把 Chatwoot 现有 contact 的 Xboard 信息一次性回填到 custom_attributes';

    public function handle(): int
    {
        $cfg = app(PluginConfigService::class)->getDbConfig('chatwoot_sync');

        $client = ChatwootClient::fromConfig($cfg);
        if ($client === null) {
            $this->error('Chatwoot 配置不完整，请到 Xboard 后台 → 插件 → ChatwootSync 填写：');
            $this->error('  - chatwoot_base_url（或 chatwoot_internal_url）');
            $this->error('  - chatwoot_api_token');
            $this->error('  - chatwoot_account_id');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $onlyWithEmail = (bool) $this->option('only-with-email');
        $rateMs = max(0, (int) $this->option('rate'));
        $maxPages = max(0, (int) $this->option('max-pages'));
        $startPage = max(1, (int) $this->option('start-page'));
        $maxFailureRate = max(0.0, (float) $this->option('max-failure-rate'));
        $maxConsecutive = max(1, (int) $this->option('max-consecutive-failures'));
        $page = $startPage;

        $xboardBaseUrl = (string) (admin_setting('app_url') ?: url('/'));

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . "开始回填 Chatwoot contacts (起始页: {$page}，地址: {$client->baseUrl()})");

        $stats = [
            'total' => 0,
            'matched' => 0,
            'no_xboard' => 0,
            'no_email_skipped' => 0,
            'attempted' => 0,
            'failed' => 0,
            'pages_failed' => 0,
        ];
        $consecutive = 0;
        $lastPage = null;   // 从 meta.count 算出的最后一页；第一页拿到后才知道
        $perPage = 15;
        $aborted = null;

        while (true) {
            $result = $this->fetchPage($client, $page);

            if ($result === null) {
                $stats['pages_failed']++;
                $consecutive += $perPage;
                $this->warn("page {$page}: 取列表失败（已重试），跳过这一页");

                if ($lastPage === null) {
                    $aborted = "第 {$page} 页取不到，不知道一共多少页";
                    break;
                }
                if ($consecutive >= $maxConsecutive) {
                    $aborted = "连续失败 {$consecutive} 个，Chatwoot 可能不可用";
                    break;
                }
                if ($page >= $lastPage || $this->reachedMaxPages($page, $startPage, $maxPages)) {
                    break;
                }
                $page++;
                continue;
            }

            $contacts = $result['payload'];
            if ($lastPage === null) {
                $count = (int) ($result['meta']['count'] ?? 0);
                $perPage = max(1, count($contacts) ?: 15);
                $lastPage = $count > 0 ? (int) ceil($count / $perPage) : $page;
            }

            if (empty($contacts)) {
                $this->line("page {$page}: 0 contact，结束");
                break;
            }

            $this->line("page {$page}: " . count($contacts) . " contact");

            foreach ($contacts as $contact) {
                $stats['total']++;
                $contactId = (int) ($contact['id'] ?? 0);
                $email = strtolower(trim((string) ($contact['email'] ?? '')));

                if ($email === '' && $onlyWithEmail) {
                    $stats['no_email_skipped']++;
                    continue;
                }

                $user = $email !== ''
                    ? User::with('plan')->byEmail($email)->first()
                    : null;

                if ($user) {
                    $stats['matched']++;
                } else {
                    $stats['no_xboard']++;
                }

                $attrs = AttributeMapper::map($user, $xboardBaseUrl);

                if ($dryRun) {
                    $this->line(sprintf(
                        '  contact#%d <%s> -> %s (plan=%s, balance=%s)',
                        $contactId,
                        $email ?: '(no-email)',
                        $attrs['xboard_status'] ?? '?',
                        $attrs['xboard_plan'] ?? '-',
                        $attrs['xboard_balance'] ?? '-',
                    ));
                    continue;
                }

                $stats['attempted']++;
                $error = null;
                try {
                    $ok = $client->updateContact($contactId, $attrs);
                } catch (\Throwable $e) {
                    $ok = false;
                    $error = $e;
                }

                if ($ok) {
                    $consecutive = 0;
                } else {
                    $stats['failed']++;
                    $consecutive++;
                    $this->warn("  contact#{$contactId} 更新失败" . ($error ? '：' . substr($error->getMessage(), 0, 160) : ''));
                    if ($error) {
                        Log::warning('[ChatwootSync] backfill updateContact error', [
                            'contact_id' => $contactId,
                            'error' => substr($error->getMessage(), 0, 300),
                        ]);
                    }
                    if ($consecutive >= $maxConsecutive) {
                        $aborted = "连续失败 {$consecutive} 个，Chatwoot 可能不可用";
                        break 2;
                    }
                }

                if ($rateMs > 0) {
                    usleep($rateMs * 1000);
                }
            }

            if ($this->reachedMaxPages($page, $startPage, $maxPages)) {
                $this->line("达到 max-pages={$maxPages}，停止");
                break;
            }
            $page++;
        }

        // 失败比例：取不到的页按每页条数折算进分子分母
        $lostOnPages = $stats['pages_failed'] * $perPage;
        $denominator = $stats['attempted'] + $lostOnPages;
        $failedTotal = $stats['failed'] + $lostOnPages;
        $failureRate = $denominator > 0 ? $failedTotal / $denominator * 100 : 0.0;
        $failedRun = $aborted !== null || $failureRate > $maxFailureRate;

        $this->newLine();
        $this->info('=== 回填完成 ===');
        $this->table(
            ['指标', '数量'],
            [
                ['总处理', $stats['total']],
                ['匹配 Xboard 用户', $stats['matched']],
                ['Xboard 无此用户', $stats['no_xboard']],
                ['因无 email 跳过', $stats['no_email_skipped']],
                ['尝试更新', $stats['attempted']],
                ['更新失败', $stats['failed']],
                ['取不到的列表页', $stats['pages_failed']],
                ['失败占比', sprintf('%.2f%%（门槛 %s%%）', $failureRate, $maxFailureRate)],
            ]
        );
        if ($aborted !== null) {
            $this->error("提前停止：{$aborted}");
        }

        $logContext = $stats + [
            'failure_rate_pct' => round($failureRate, 3),
            'max_failure_rate_pct' => $maxFailureRate,
            'aborted' => $aborted,
            'base_url' => $client->baseUrl(),
            'dry_run' => $dryRun,
        ];
        if ($failedRun) {
            Log::error('[ChatwootSync] backfill failed', $logContext);
        } else {
            Log::info('[ChatwootSync] backfill finished', $logContext);
        }

        return $failedRun ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 取一页 contact；Chatwoot 报错或连不上时重试，仍失败返回 null
     */
    private function fetchPage(ChatwootClient $client, int $page): ?array
    {
        $attempts = count(self::PAGE_RETRY_DELAYS) + 1;
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                sleep(self::PAGE_RETRY_DELAYS[$i - 1]);
            }
            try {
                $result = $client->listContacts($page);
                if ($result['ok'] ?? true) {
                    return $result;
                }
            } catch (\Throwable $e) {
                Log::warning('[ChatwootSync] backfill listContacts error', [
                    'page' => $page,
                    'attempt' => $i + 1,
                    'error' => substr($e->getMessage(), 0, 300),
                ]);
            }
        }
        return null;
    }

    private function reachedMaxPages(int $page, int $startPage, int $maxPages): bool
    {
        return $maxPages > 0 && ($page - $startPage + 1) >= $maxPages;
    }
}
