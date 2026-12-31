<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderPrintDocumentService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test số tiền trên phiếu đơn hàng: đơn đã thu tiền
 * hiện "Đã thanh toán" và "CÒN LẠI", đơn chưa thu giữ nguyên bố cục cũ.
 * =====================================================================
 */
class OrderPrintPaidAmountTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Dựng HTML phiếu của đơn 308.000đ với số tiền đã trả cho trước. */
    private function renderWithPaid(float $paid): string
    {
        $order = Order::factory()->create([
            'subtotal'     => 308000,
            'total_amount' => 308000,
            'paid_amount'  => $paid,
        ]);

        return view('order::print', [
            'documents' => [app(OrderPrintDocumentService::class)->buildDocument($order->fresh(['customer', 'items']))],
        ])->render();
    }

    /** CHỨC NĂNG: Đơn đã cọc phải nêu rõ số đã trả và số còn lại. */
    public function test_partially_paid_order_shows_paid_and_remaining_amount(): void
    {
        $html = $this->renderWithPaid(100000);

        $this->assertStringContainsString('Đã thanh toán</span>', $html);
        $this->assertMatchesRegularExpression('/CÒN LẠI\s*<\/div>\s*<div class="summary-total-price">\s*208\.000 VNĐ/u', $html);
    }

    /** CHỨC NĂNG: Đơn chưa thu tiền không có dòng mới, ô số to vẫn là tổng tiền. */
    public function test_unpaid_order_keeps_total_as_main_amount(): void
    {
        $html = $this->renderWithPaid(0);

        $this->assertStringNotContainsString('CÒN LẠI', $html);
        $this->assertMatchesRegularExpression('/TỔNG THANH TOÁN\s*<\/div>\s*<div class="summary-total-price">\s*308\.000 VNĐ/u', $html);
    }
}
