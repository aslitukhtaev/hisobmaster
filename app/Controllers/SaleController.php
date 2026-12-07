<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\View;
use App\Desktop\Desktop;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DebtTransaction;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Sale;
use App\Models\Settings;
use App\Models\Shop;
use PDOException;
use RuntimeException;

class SaleController
{
    public function index(Request $request): void
    {
        $shopId = (int) Auth::shopId();
        $from = (string) $request->input('from', '');
        $to = (string) $request->input('to', '');
        $filtered = valid_ymd($from) && valid_ymd($to) && $from <= $to;

        // A long range is shown 100 at a time (the export still has them all).
        $perPage = 100;
        $page = page_number($request);
        $sales = $filtered ? Sale::rangeByShop($shopId, $from, $to, $perPage + 1, ($page - 1) * $perPage) : Sale::recentByShop($shopId);
        $hasNext = $filtered && count($sales) > $perPage;
        if ($hasNext) {
            array_pop($sales);
        }

        View::render('sales/index', [
            'sales' => $sales,
            'page' => $filtered ? $page : 1,
            'hasNext' => $hasNext,
            'rangeSummary' => $filtered ? Sale::rangeSummary($shopId, $from, $to) : null,
            'today' => Sale::todaysSummary($shopId),
            'from' => $from,
            'to' => $to,
            'filtered' => $filtered,
        ]);
    }

    /**
     * CSV export of the sales list — the same rows recentByShop()/rangeByShop()
     * would show on screen for the from/to filter currently in effect (see
     * index() above), so the exported row count always matches what's on the
     * page.
     */
    public function exportCsv(Request $request): void
    {
        $shopId = (int) Auth::shopId();
        $from = (string) $request->input('from', '');
        $to = (string) $request->input('to', '');
        $filtered = valid_ymd($from) && valid_ymd($to) && $from <= $to;

        $sales = $filtered ? Sale::rangeByShop($shopId, $from, $to) : Sale::recentByShop($shopId);

        $filename = 'sotuvlar_' . ($filtered ? $from . '_' . $to : date('Y-m-d')) . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        csv_row($out, [t('sale_date'), t('cashier'), t('customer'), t('total'), t('payment_type')]);
        foreach ($sales as $sale) {
            csv_row($out, [
                local_datetime($sale['created_at']),
                $sale['cashier_name'] ?? '',
                $sale['customer_name'] ?? '',
                number_format((float) $sale['total'], 2, '.', ''),
                t('payment_' . $sale['payment_type']),
            ]);
        }

        fclose($out);
        exit;
    }

    public function newForm(Request $request): void
    {
        $shopId = (int) Auth::shopId();

        $variantsByProduct = [];
        foreach (ProductVariant::activeAllByShop($shopId) as $variant) {
            $variantsByProduct[(int) $variant['product_id']][] = $variant;
        }

        // A product with no active variants is sellable directly (needs its
        // own stock); a product WITH active variants is only sellable through
        // one of them (see Sale::create()), so it belongs in the list whenever
        // at least one of its variants still has stock, even if the parent's
        // own stock_qty (unused in that case) happens to be 0.
        $activeProducts = array_values(array_filter(
            Product::allByShop($shopId),
            static function (array $p) use ($variantsByProduct): bool {
                if ($p['status'] !== 'active') {
                    return false;
                }
                $variants = $variantsByProduct[(int) $p['id']] ?? [];
                if (!empty($variants)) {
                    return array_sum(array_map(static fn (array $v) => (float) $v['stock_qty'], $variants)) > 0;
                }
                return (float) $p['stock_qty'] > 0;
            }
        ));

        // Natural order for the till list: "Tovar 2" before "Tovar 10".
        usort($activeProducts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        // Barcodes of products that exist but have nothing left: a scan of one
        // says "qolmagan" instead of "not found, add it as a new product".
        $emptyBarcodes = [];
        foreach (Product::allByShop($shopId) as $p) {
            if ($p['status'] !== 'active') {
                continue;
            }
            $variants = $variantsByProduct[(int) $p['id']] ?? [];
            foreach ($variants as $v) {
                if ($v['barcode'] !== null && $v['barcode'] !== '' && (float) $v['stock_qty'] <= 0) {
                    $emptyBarcodes[(string) $v['barcode']] = $p['name'] . ' — ' . $v['variant_label'];
                }
            }
            if ($p['barcode'] !== null && $p['barcode'] !== '' && empty($variants) && (float) $p['stock_qty'] <= 0) {
                $emptyBarcodes[(string) $p['barcode']] = $p['name'];
            }
        }

        // The till's category buttons: only categories something can be sold
        // from right now, and only when there are two or more of them.
        $tillCategories = [];
        foreach ($activeProducts as $p) {
            if ($p['category_id'] !== null && $p['category_name'] !== null) {
                $tillCategories[(int) $p['category_id']] = $p['category_name'];
            }
        }
        uasort($tillCategories, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
        if (count($tillCategories) < 2) {
            $tillCategories = [];
        }

        $productsJson = array_map(static function (array $p) use ($variantsByProduct): array {
            $variants = $variantsByProduct[(int) $p['id']] ?? [];

            return [
                'id' => (int) $p['id'],
                'name' => $p['name'],
                'unit' => $p['unit'],
                'price' => (float) $p['sell_price'],
                'stock' => (float) $p['stock_qty'],
                'barcode' => $p['barcode'],
                'wholesale' => ($p['wholesale_price'] ?? null) !== null ? (float) $p['wholesale_price'] : null,
                'category' => $p['category_id'] !== null ? (int) $p['category_id'] : null,
                'fractional' => unit_allows_fraction($p['unit']),
                'variants' => array_map(static function (array $v) use ($p): array {
                    return [
                        'id' => (int) $v['id'],
                        'label' => $v['variant_label'],
                        'price' => $v['sell_price'] !== null ? (float) $v['sell_price'] : (float) $p['sell_price'],
                        'stock' => (float) $v['stock_qty'],
                        'barcode' => $v['barcode'],
                        'wholesale' => ($v['wholesale_price'] ?? null) !== null ? (float) $v['wholesale_price'] : null,
                    ];
                }, $variants),
            ];
        }, $activeProducts);

        // allByShop() keeps the dropdown's existing alphabetical order; the
        // current balance/credit_limit are looked up separately (from
        // allWithBalance(), which already joins each customer's latest
        // debt_transactions balance — see Customer::allWithBalance()) and
        // merged in by id, so this doesn't change who's listed or in what
        // order, only what each option additionally carries for sale.js's
        // credit-limit warning.
        $balanceById = [];
        foreach (Customer::allWithBalance($shopId, false) as $c) {
            $balanceById[(int) $c['id']] = [
                'balance' => (float) ($c['balance'] ?? 0),
                'creditLimit' => $c['credit_limit'] !== null ? (float) $c['credit_limit'] : null,
            ];
        }

        $customersJson = array_map(static function (array $c) use ($balanceById): array {
            $extra = $balanceById[(int) $c['id']] ?? ['balance' => 0.0, 'creditLimit' => null];
            return [
                'id' => (int) $c['id'],
                'name' => $c['full_name'],
                'phone' => $c['phone'],
                'balance' => $extra['balance'],
                'creditLimit' => $extra['creditLimit'],
            ];
        }, Customer::allByShop($shopId));

        // The sale just rung up: store() sends the till to /sales/new?sold=<id>
        // (the page then drops ?sold from the address, so a reload doesn't
        // show or print it again). In the address, not the session: a
        // one-time session value could be used up by another page load and
        // the till then neither cleared the sold cart nor printed its receipt.
        // Only this cashier's sale of the last few minutes.
        $lastSale = null;
        $lastChange = 0.0;
        $soldId = (int) $request->input('sold', 0);
        if ($soldId > 0) {
            $sold = Sale::find($soldId, $shopId);
            $createdAt = $sold !== null ? strtotime($sold['created_at'] . ' UTC') : false;
            if ($sold !== null && (int) $sold['cashier_id'] === (int) Auth::id()
                && $createdAt !== false && $createdAt >= time() - 900) {
                $lastSale = $sold;
            }
        }
        if ($lastSale !== null && (float) ($lastSale['cash_received'] ?? 0) > 0) {
            $naqdPaid = 0.0;
            foreach (Sale::payments((int) $lastSale['id']) as $payment) {
                if ($payment['payment_type'] === 'naqd') {
                    $naqdPaid += (float) $payment['amount'];
                }
            }
            $lastChange = max(0.0, (float) $lastSale['cash_received'] - $naqdPaid);
        }

        View::render('sales/new', [
            'lastSale' => $lastSale,
            'lastChange' => $lastChange,
            'paperWidth' => (int) (Shop::find($shopId)['receipt_printer_width'] ?? 80),
            'isDesktop' => Desktop::enabled(),
            'shopName' => (string) (Shop::find($shopId)['name'] ?? ''),
            'productsJson' => json_encode($productsJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            'tillCategories' => $tillCategories,
            'emptyBarcodesJson' => json_encode((object) $emptyBarcodes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            // The Chakana / Optom switch: shop setting on and the cashier allowed.
            'wholesaleEnabled' => Settings::wholesaleEnabled($shopId) && Auth::can('wholesale'),
            'customersJson' => json_encode($customersJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            'hasProducts' => count($activeProducts) > 0,
            'canDiscount' => Auth::can('discount'),
        ]);
    }

    public function store(Request $request): void
    {
        $shopId = (int) Auth::shopId();
        $cashierId = (int) Auth::id();

        $cartRaw = (string) $request->input('cart', '[]');
        $cart = json_decode($cartRaw, true);

        $discountRaw = $request->input('discount', 0);
        $naqdRaw = $request->input('naqd_amount', 0);
        $kartaRaw = $request->input('karta_amount', 0);
        $qrRaw = $request->input('qr_amount', 0);
        $discount = is_numeric($discountRaw) ? (float) $discountRaw : 0.0;
        $naqdAmount = is_numeric($naqdRaw) ? (float) $naqdRaw : 0.0;
        $kartaAmount = is_numeric($kartaRaw) ? (float) $kartaRaw : 0.0;
        $qrAmount = is_numeric($qrRaw) ? (float) $qrRaw : 0.0;
        $customerIdInput = trim((string) $request->input('customer_id', ''));
        $customerName = trim((string) $request->input('customer_name', ''));
        $customerPhone = trim((string) $request->input('customer_phone', ''));
        $priceType = $request->input('price_type') === 'wholesale' ? 'wholesale' : 'retail';

        // The till's id for this checkout (sale.js): the same cart sent again
        // — a second press, a reload while the first was still on its way, an
        // answer lost on a bad connection — is the sale already made, never a
        // second one (and never an error that brings the sold cart back).
        $saleToken = strtolower(trim((string) $request->input('sale_token', '')));
        $saleToken = preg_match('/^[0-9a-f]{32}$/', $saleToken) === 1 ? $saleToken : null;
        if ($saleToken !== null && ($doneId = Sale::idByUuid($shopId, $saleToken)) !== null) {
            redirect('/sales/new?sold=' . $doneId);
        }

        // Optom needs the shop setting and the user's own "wholesale" permission.
        if ($priceType === 'wholesale' && (!wholesale_enabled() || !Auth::can('wholesale'))) {
            flash('error', t('wholesale_not_allowed'));
            keep_old(['cart' => (string) $request->input('cart', '[]')]);
            redirect('/sales/new');
        }

        // Kept across every redirect-back-with-error below so the cashier never
        // has to re-build the cart from scratch after a validation failure.
        $old = [
            'cart' => $cartRaw,
            'discount' => (string) $discount,
            'naqd_amount' => (string) $naqdAmount,
            'karta_amount' => (string) $kartaAmount,
            'qr_amount' => (string) $qrAmount,
            'customer_id' => $customerIdInput,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'price_type' => $priceType,
        ];

        if (!is_array($cart) || empty($cart)) {
            flash('error', t('empty_cart'));
            keep_old($old);
            redirect('/sales/new');
        }

        foreach ([$discountRaw, $naqdRaw, $kartaRaw, $qrRaw] as $raw) {
            if (!valid_money($raw === '' || $raw === null ? 0 : $raw)) {
                flash('error', is_numeric($raw) && (float) $raw > 0 ? t('amount_too_large') : t('payment_amount_invalid'));
                keep_old($old);
                redirect('/sales/new');
            }
        }

        if ($discount > 0 && !Auth::can('discount')) {
            flash('error', t('discount_not_allowed'));
            keep_old(array_merge($old, ['discount' => '0']));
            redirect('/sales/new');
        }

        $normalizedPhone = normalize_phone($customerPhone);
        if ($normalizedPhone === null) {
            flash('error', t('phone_invalid'));
            keep_old($old);
            redirect('/sales/new');
        }
        $customerPhone = $normalizedPhone;

        $items = [];
        foreach ($cart as $row) {
            if (!isset($row['product_id'], $row['qty'])) {
                continue;
            }
            $items[] = [
                'product_id' => (int) $row['product_id'],
                'qty' => (float) $row['qty'],
                'variant_id' => !empty($row['variant_id']) ? (int) $row['variant_id'] : null,
            ];
        }

        // Whether the sale ends up leaving any qarz (debt) remainder isn't known
        // until Sale::create() has resolved real prices/discount, so a customer
        // is resolved here whenever one was given, regardless of the naqd/karta
        // split — Sale::create() itself throws customer_required_for_debt if a
        // debt remainder turns out to need one and none was provided.
        $customerId = null;
        if ($customerIdInput !== '') {
            $existing = Customer::find((int) $customerIdInput, $shopId);
            $customerId = $existing ? (int) $existing['id'] : null;
        }
        if ($customerId === null && $customerName !== '') {
            $customerId = Customer::findOrCreate($shopId, $customerName, $customerPhone !== '' ? $customerPhone : null);
        }

        try {
            $saleId = Sale::create($shopId, $cashierId, $items, $naqdAmount, $kartaAmount, $discount, $customerId, $qrAmount, $priceType, $saleToken);
        } catch (PDOException $e) {
            // The same checkout, sent twice at once: the other one made it.
            if ($saleToken !== null && ($doneId = Sale::idByUuid($shopId, $saleToken)) !== null) {
                redirect('/sales/new?sold=' . $doneId);
            }
            // A raw driver-level failure (e.g. a lock-contention edge case) —
            // never shown to the user verbatim, since PDOException extends
            // RuntimeException and would otherwise fall into the branch below
            // and get treated as one of Sale::create()'s own translation keys.
            log_exception($e);
            flash('error', t('unexpected_error'));
            keep_old($old);
            redirect('/sales/new');
        } catch (RuntimeException $e) {
            // Sale::create() throws either a plain translation key (e.g.
            // 'insufficient_stock') or 'insufficient_stock:Product name' when it
            // needs to name the product that ran out — see Sale::create().
            [$errorKey, $errorProduct] = array_pad(explode(':', $e->getMessage(), 2), 2, null);
            flash('error', $errorProduct !== null ? t($errorKey, ['product' => $errorProduct]) : t($errorKey));
            keep_old($old);
            redirect('/sales/new');
        }

        $sale = Sale::find($saleId, $shopId);
        ActivityLog::record($shopId, $cashierId, 'sale_created', [
            'sale_id' => $sale !== null ? receipt_number($sale) : (string) $saleId,
            'total' => money((float) ($sale['total'] ?? 0)),
        ]);

        // Straight back to an empty till for the next customer: the new-sale
        // page shows this sale once (total, change, receipt link) and, in the
        // desktop app, prints its receipt by itself — not again on a reload.
        redirect('/sales/new?sold=' . $saleId);
    }

    /**
     * GET /sales/token/{token}: whether the till's checkout went through.
     * The till asks when it was left with a sale it doesn't know the end of
     * (the connection dropped, the page was reloaded meanwhile): if it did,
     * the till shows it as sold — cart cleared, receipt printed.
     */
    public function byToken(Request $request, string $token): void
    {
        $token = strtolower($token);
        $id = preg_match('/^[0-9a-f]{32}$/', $token) === 1 ? Sale::idByUuid((int) Auth::shopId(), $token) : null;
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['id' => $id]);
    }

    public function receipt(Request $request, string $id): void
    {
        $shopId = (int) Auth::shopId();
        $sale = Sale::find((int) $id, $shopId);

        if (!$sale) {
            abort_404();
        }

        $refundableLines = Refund::refundableForSale((int) $id);
        $canRefund = array_reduce(
            $refundableLines,
            static fn (bool $carry, array $line): bool => $carry || (float) $line['remaining_qty'] > 0.0001,
            false
        );

        View::render('sales/receipt', [
            'sale' => $sale,
            'items' => Sale::items((int) $id),
            'payments' => Sale::payments((int) $id),
            'refunds' => Refund::historyForSale((int) $id),
            'canRefund' => $canRefund,
            'shop' => Shop::find($shopId),
            'debtTotals' => $this->debtTotals($sale),
        ]);
    }

    /** The customer's debt before and after a credit sale, for the receipt; null for any other sale. */
    private function debtTotals(array $sale): ?array
    {
        if (empty($sale['customer_id']) || round((float) $sale['total'] - (float) $sale['paid_amount'], 2) <= 0) {
            return null;
        }

        return DebtTransaction::balanceAroundSale((int) $sale['customer_id'], (int) $sale['id']);
    }

    /** The receipt alone at the paper's width — what the desktop app prints. */
    public function printReceipt(Request $request, string $id): void
    {
        $shopId = (int) Auth::shopId();
        $sale = Sale::find((int) $id, $shopId);

        if (!$sale) {
            abort_404();
        }

        $shop = Shop::find($shopId);
        header('Cache-Control: no-store');
        View::render('sales/print', [
            'sale' => $sale,
            'items' => Sale::items((int) $id),
            'payments' => Sale::payments((int) $id),
            'refunds' => Refund::historyForSale((int) $id),
            'shop' => $shop,
            'debtTotals' => $this->debtTotals($sale),
            'paperWidth' => (int) ($shop['receipt_printer_width'] ?? 80),
        ], 'layouts/receipt-print');
    }

    public function refundForm(Request $request, string $id): void
    {
        $shopId = (int) Auth::shopId();
        $sale = Sale::find((int) $id, $shopId);

        if (!$sale) {
            abort_404();
        }

        $lines = Refund::refundableForSale((int) $id);
        $hasRefundable = array_reduce(
            $lines,
            static fn (bool $carry, array $line): bool => $carry || (float) $line['remaining_qty'] > 0.0001,
            false
        );

        if (!$hasRefundable) {
            flash('error', t('no_refundable_items'));
            redirect("/sales/{$id}");
        }

        View::render('sales/refund', [
            'sale' => $sale,
            'lines' => $lines,
        ]);
    }

    public function refundStore(Request $request, string $id): void
    {
        $shopId = (int) Auth::shopId();
        $userId = (int) Auth::id();
        $sale = Sale::find((int) $id, $shopId);

        if (!$sale) {
            flash('error', t('sale_not_found'));
            redirect('/sales');
        }

        $qtyInputs = $request->input('qty', []);
        $reason = trim((string) $request->input('reason', ''));

        $lines = [];
        if (is_array($qtyInputs)) {
            foreach ($qtyInputs as $saleItemId => $qtyRaw) {
                $qty = (float) $qtyRaw;
                if ($qty > 0) {
                    $lines[] = ['sale_item_id' => (int) $saleItemId, 'qty' => $qty];
                }
            }
        }

        if (empty($lines)) {
            flash('error', t('refund_no_items_selected'));
            redirect("/sales/{$id}/refund");
        }

        try {
            $refundId = Refund::create($shopId, (int) $id, $userId, $lines, $reason !== '' ? $reason : null);
        } catch (PDOException $e) {
            log_exception($e);
            flash('error', t('unexpected_error'));
            redirect("/sales/{$id}/refund");
        } catch (RuntimeException $e) {
            flash('error', t($e->getMessage()));
            redirect("/sales/{$id}/refund");
        }

        $refund = null;
        foreach (Refund::historyForSale((int) $id) as $entry) {
            if ((int) $entry['id'] === $refundId) {
                $refund = $entry;
                break;
            }
        }

        ActivityLog::record($shopId, $userId, 'refund_created', [
            'sale_id' => receipt_number($sale),
            'amount' => money((float) ($refund['total_amount'] ?? 0)),
        ]);

        flash('success', t('refund_completed'));
        redirect("/sales/{$id}");
    }

    public function shiftReport(Request $request): void
    {
        $shopId = (int) Auth::shopId();
        $today = date('Y-m-d');
        $report = Report::shiftReport($shopId, $today);

        View::render('sales/shift-report', [
            'totals' => $report['totals'],
            'byCashier' => $report['by_cashier'],
            'today' => $today,
        ]);
    }
}
