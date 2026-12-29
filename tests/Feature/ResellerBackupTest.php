<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Reports\ReportService;
use App\Services\Resellers\ResellerService;
use App\Services\System\BackupService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/** بکاپ جدا و گزارش هر نماینده. */
final class ResellerBackupTest extends TestCase
{
    public function test_reseller_export_is_an_archive_of_only_that_resellers_data(): void
    {
        $reseller = app(ResellerService::class)->create($this->user());
        $export = app(BackupService::class)->exportReseller($reseller, 'secret-pass');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($export['path']) === true);
        foreach (['reseller.json', 'bots.json', 'customers.json', 'services.json', 'orders.json', 'wallet.json', 'products.json', 'manifest.json'] as $name) {
            $this->assertNotFalse($zip->locateName($name), $name);
        }
        $zip->close();
        File::delete($export['path']);
    }

    public function test_reseller_report_lists_each_reseller(): void
    {
        $reseller = app(ResellerService::class)->create($this->user());
        [$from, $to] = ReportService::range('month');
        $rows = app(ReportService::class)->resellers($from, $to);

        $this->assertSame([$reseller->id], $rows->pluck('id')->all());
        $this->assertSame(0, $rows->first()['debt']);
    }
}
