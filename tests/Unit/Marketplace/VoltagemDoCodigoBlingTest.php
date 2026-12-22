<?php

namespace Tests\Unit\Marketplace;

use App\Modules\Marketplace\Drivers\TikTokShopDriver;
use PHPUnit\Framework\TestCase;

class VoltagemDoCodigoBlingTest extends TestCase
{
    public function test_le_a_voltagem_do_codigo_do_tiktok(): void
    {
        $this->assertSame('Voltagem: 220V', TikTokShopDriver::voltagemDoCodigo('MAQ-ALGODÃODOCE-220V'));
        $this->assertSame('Voltagem: 110V', TikTokShopDriver::voltagemDoCodigo('MAQ-ALGODÃODOCE-120V'));
        $this->assertSame('Voltagem: 110V', TikTokShopDriver::voltagemDoCodigo('kz-moedor-127v'));
        $this->assertSame('Voltagem: Bivolt', TikTokShopDriver::voltagemDoCodigo('PENTE-BIVOLT-PRE'));
        $this->assertNull(TikTokShopDriver::voltagemDoCodigo('ELE-PEN-SEM-CHA-BRA-0001'));
        $this->assertNull(TikTokShopDriver::voltagemDoCodigo('KIT-SOQUETE-61P'));
    }
}
