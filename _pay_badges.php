<?php
/**
 * Alt bilgideki güvenli ödeme rozetleri. Kart logoları yalnızca kartla ödeme (PayTR) açıkken gösterilir;
 * Havale/EFT yalnızca ayarlardan açıksa. Logolar metin tabanlı satır içi rozetlerdir (dış dosya/CDN yok).
 */
$pb_card = function_exists('paytr_enabled') && paytr_enabled();
?>
<div class="pay-badges d-flex flex-wrap justify-content-center align-items-center gap-2 pt-4" role="group" aria-label="Ödeme yöntemleri">
    <span class="pay-badge"><i class="bi bi-shield-lock-fill me-1"></i>256-bit SSL</span>
    <?php if ($pb_card): ?>
        <span class="pay-badge pay-visa" title="Visa">VISA</span>
        <span class="pay-badge pay-mc" title="Mastercard"><span class="mc-dot mc-r"></span><span class="mc-dot mc-y"></span>mastercard</span>
        <span class="pay-badge pay-troy" title="Troy">troy</span>
        <span class="pay-badge"><i class="bi bi-credit-card-2-front-fill me-1"></i>PayTR güvencesiyle</span>
    <?php endif; ?>
    <?php if (function_exists('eft_enabled') && eft_enabled()): ?>
        <span class="pay-badge"><i class="bi bi-bank me-1"></i>Havale / EFT</span>
    <?php endif; ?>
</div>
<style>
.pay-badge{display:inline-flex;align-items:center;background:#fff;color:#333;border-radius:6px;padding:3px 10px;font-size:.75rem;font-weight:700;line-height:1.4;white-space:nowrap}
.pay-visa{color:#1a1f71;font-style:italic;letter-spacing:.5px;font-size:.85rem}
.pay-mc{color:#222;font-weight:600}
.mc-dot{display:inline-block;width:12px;height:12px;border-radius:50%;margin-right:-4px}
.mc-r{background:#eb001b}.mc-y{background:#f79e1b;opacity:.9;margin-right:4px}
.pay-troy{color:#00aaa0;font-size:.85rem;letter-spacing:.3px}
</style>
