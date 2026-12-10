<?php

namespace Tests\Unit;

use App\Models\CaAssessment;
use App\Models\Category;
use App\Models\Service;
use App\Models\SubCategory;
use App\Services\Sampling\AutoDistributionEngineService;
use PHPUnit\Framework\TestCase;

class IcrmCategoryAlignmentTest extends TestCase
{
    private function makeAssessment(?string $catName, ?string $subCatName, array $attrs = []): CaAssessment
    {
        $asm = new CaAssessment();
        $asm->forceFill(array_merge([
            'ticket_id' => 'RPHKF2G5',
            'icrm_ticket_id' => 'RPHKF2G5',
            'ichat_ticket_id' => null,
            'omni_ticket_id' => null,
            'customer_type' => null,
            'customer_idpel' => null,
            'hashtag' => null,
            'summary' => null,
        ], $attrs));

        if ($catName !== null) {
            $asm->setRelation('category', new Category(['name' => $catName]));
        }
        if ($subCatName !== null) {
            $asm->setRelation('subCategory', new SubCategory(['name' => $subCatName]));
        }

        return $asm;
    }

    public function test_explicit_icrm_nama_kelompok_is_preserved_across_shared_sub_categories(): void
    {
        $sharedCases = [
            ['INFORMASI', 'PEMASANGAN'],
            ['KELUHAN', 'PEMASANGAN'],
            ['INFORMASI', 'ISOLIR'],
            ['KELUHAN', 'ISOLIR'],
            ['INFORMASI', 'BILLING'],
            ['KELUHAN', 'BILLING'],
            ['GANGGUAN', 'BILLING'],
            ['INFORMASI', 'DEAKTIVASI'],
            ['KELUHAN', 'DEAKTIVASI'],
            ['GANGGUAN', 'DEAKTIVASI'],
            ['INFORMASI', 'UPGRADE'],
            ['KELUHAN', 'UPGRADE'],
            ['PERMOHONAN', 'UPGRADE'],
            ['INFORMASI', 'DOWNGRADE'],
            ['KELUHAN', 'DOWNGRADE'],
            ['INFORMASI', 'PERMOHONAN PENDAFTARAN'],
            ['KELUHAN', 'PERMOHONAN PENDAFTARAN'],
            ['INFORMASI', 'REFUND'],
            ['KELUHAN', 'PENGEMBALIAN DANA / REFUND'],
            ['INFORMASI', 'REBOOT BY ACS'],
            ['KELUHAN', 'REBOOT BY ACS'],
            ['KELUHAN', 'INTERNET SLOW'],
            ['GANGGUAN', 'INTERNET SLOW'],
            ['KELUHAN', 'LINK LOSS'],
            ['GANGGUAN', 'LINK LOSS'],
            ['INFORMASI', 'GANTI NAMA SSID'],
            ['KELUHAN', 'GANTI NAMA SSID'],
            ['INFORMASI', 'GANTI PASSWORD'],
            ['KELUHAN', 'GANTI PASSWORD'],
            ['INFORMASI', 'UBAH DATA'],
            ['GANGGUAN', 'UBAH DATA'],
        ];

        foreach ($sharedCases as [$expectedCategory, $subCategory]) {
            $asm = $this->makeAssessment($expectedCategory, $subCategory);
            $this->assertSame(
                $expectedCategory,
                AutoDistributionEngineService::resolveCategoryName($asm),
                "Failed keeping explicit category {$expectedCategory} for sub-category {$subCategory}"
            );
            $this->assertSame(
                $subCategory,
                AutoDistributionEngineService::resolveSubCategoryName($asm)
            );
        }
    }

    public function test_missing_or_generic_category_falls_back_to_sub_category_prefix_or_keywords(): void
    {
        $prefixedKeluhan = $this->makeAssessment('UMUM', 'KELUHAN - PETUGAS GANGGUAN');
        $this->assertSame('KELUHAN', AutoDistributionEngineService::resolveCategoryName($prefixedKeluhan));

        $prefixedInfo = $this->makeAssessment('-', 'INFORMASI - BILLING');
        $this->assertSame('INFORMASI', AutoDistributionEngineService::resolveCategoryName($prefixedInfo));

        $prefixedGangguan = $this->makeAssessment('', 'GANGGUAN - LINK LOSS');
        $this->assertSame('GANGGUAN', AutoDistributionEngineService::resolveCategoryName($prefixedGangguan));

        $untaggedOutage = $this->makeAssessment('LAINNYA', 'ONT OFFLINE');
        $this->assertSame('GANGGUAN', AutoDistributionEngineService::resolveCategoryName($untaggedOutage));
    }

    public function test_baku_ticket_info_preserves_ichat_ref_icrm_and_pelanggan_idpel(): void
    {
        $asm = $this->makeAssessment('INFORMASI', 'PEMASANGAN', [
            'ticket_id' => '276029',
            'ichat_ticket_id' => '276029',
            'icrm_ticket_id' => 'RPHKF2G5',
            'customer_type' => 'PELANGGAN',
            'customer_idpel' => '141300079974',
            'hashtag' => '#ICHAT:276029 #ICRM:RPHKF2G5 #PELANGGAN:141300079974',
            'source_ca' => 'CA-276029',
            'source_layanan' => 'MYICON',
        ]);
        $asm->setRelation('service', new Service(['code' => 'DIGILIVE', 'name' => 'Digilive']));

        $baku = AutoDistributionEngineService::resolveBakuTicketInfo($asm);

        $this->assertSame('276029', $baku['canonical_id']);
        $this->assertSame('ICHAT', $baku['baku_type']);
        $this->assertSame('RPHKF2G5', $baku['icrm_id']);
        $this->assertTrue($baku['is_digilive']);
        $this->assertTrue($baku['is_pelanggan']);
        $this->assertSame('PELANGGAN', $baku['customer_type']);
        $this->assertSame('141300079974', $baku['customer_idpel']);
    }

    public function test_cso_o2_prefix_is_stripped_cleanly_in_identity_keys_and_site_detection(): void
    {
        $keys = AutoDistributionEngineService::getCsoIdentityKeys(null, 'CSO.O2 IQBAL THORIQ IBRAHIM');
        $this->assertContains('NAME:IQBALTHORIQIBRAHIM', $keys);

        $siteInfo = \App\Services\Sampling\NakerVerificationService::detectSite('CSO.O2 IQBAL THORIQ IBRAHIM');
        $this->assertTrue($siteInfo['is_semarang']);
        $this->assertSame('SMG', $siteInfo['site_code']);
    }
}
