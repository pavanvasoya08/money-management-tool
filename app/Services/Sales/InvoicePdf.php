<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Services\Export\SimplePdf;
use App\Support\AmountInWords;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;

/**
 * Invoice PDF (A4 portrait, Helvetica, no dependencies — the project's own PDF writer style). Everything printed
 * comes from the invoice's stored snapshots: supplier, customer, addresses, items, prices and tax; nothing is read
 * from the product, customer or GST masters. Drafts carry a "DRAFT — NOT A VALID INVOICE" mark.
 *
 * Layout: supplier block and title, invoice details, bill-to / ship-to, item table (repeats its header on new
 * pages), tax summary, totals, amount in words, bank details (when the template prints them), terms and the
 * signature area. ₹ is printed as "Rs." (standard PDF fonts have no rupee glyph).
 */
final class InvoicePdf
{
    private const W = 595.0;
    private const H = 842.0;
    private const M = 36.0;

    private SimplePdf $f;
    /** @var list<string> */
    private array $pages = [];
    /** @var array<string, string> Document labels (invoice by default; credit / debit notes override them). */
    private array $labels = [];
    private string $ops = '';
    private float $y = 0;
    private string $accent = '0.11 0.31 0.85';

    public function __construct()
    {
        $this->f = new SimplePdf();
    }

    /**
     * @param array<string, mixed> $inv @param list<array<string, mixed>> $items @param array<int, list<array<string, mixed>>> $taxes @param array<string, mixed> $tpl
     */
    public function render(array $inv, array $items, array $taxes, array $tpl, bool $draft): string
    {
        $this->accent = self::rgb((string) ($tpl['accent_color'] ?? '#1d4ed8'));
        $sup = (array) json_decode((string) $inv['supplier_snapshot'], true);
        $cus = (array) json_decode((string) $inv['customer_snapshot'], true);
        $bill = (array) json_decode((string) ($inv['billing_snapshot'] ?? ''), true);
        $ship = (array) json_decode((string) ($inv['shipping_snapshot'] ?? ''), true);
        $intra = $inv['supply_type'] === 'intra_state';
        $this->newPage();

        // Supplier and title
        $this->text(self::M, $this->y - 14, (string) ($sup['legal_name'] ?? ''), 14, true);
        $yTitle = $this->y;
        $this->y -= 30;
        if (!empty($sup['trade_name']) && $sup['trade_name'] !== $sup['legal_name']) {
            $this->text(self::M, $this->y, 'Trading as ' . $sup['trade_name'], 8);
            $this->y -= 11;
        }
        foreach ($this->wrap((string) ($sup['address'] ?? ''), 300, 8) as $l) {
            $this->text(self::M, $this->y, $l, 8);
            $this->y -= 11;
        }
        $this->text(self::M, $this->y, 'GSTIN: ' . ($sup['gstin'] ?? '') . (!empty($sup['state_name']) ? '   State: ' . $sup['state_name'] . ' (' . ($sup['state_code'] ?? '') . ')' : ''), 8, true);
        $this->y -= 11;
        $contact = trim(implode('   ', array_filter([!empty($sup['phone']) ? 'Phone: ' . $sup['phone'] : null, !empty($sup['email']) ? 'E-mail: ' . $sup['email'] : null])));
        if ($contact !== '') {
            $this->text(self::M, $this->y, $contact, 8);
            $this->y -= 11;
        }
        $title = strtoupper((string) ($tpl['title'] ?? 'Tax Invoice'));
        $this->text(self::W - self::M - $this->f->width($this->f->enc($title), 16), $yTitle - 16, $title, 16, true, $this->accent);
        if (!empty($tpl['header_note'])) {   // e.g. "Original for recipient"
            $this->text(self::W - self::M - $this->f->width($this->f->enc((string) $tpl['header_note']), 7.5), $yTitle - 30, (string) $tpl['header_note'], 7.5, false, '0.3 0.35 0.4');
        }
        $this->y -= 6;
        $this->rule(1.2, $this->accent);

        // Invoice details
        $this->y -= 14;
        // Credit / debit notes (Phase 10B) reuse this layout with their own labels and extra reference rows.
        $lbl = (array) ($tpl['labels'] ?? []) + ['number' => 'Invoice No.', 'date' => 'Invoice date', 'total' => 'Invoice total (Rs.)', 'doc' => 'Invoice', 'draft' => 'DRAFT - NOT A VALID INVOICE'];
        $this->labels = $lbl;
        $left = [[$lbl['number'], $inv['invoice_number'] ?? 'DRAFT'], [$lbl['date'], self::date((string) $inv['invoice_date'])], ['Order No.', (string) ($inv['order_number'] ?? '')]];
        foreach ((array) ($tpl['extra_rows'] ?? []) as $row) {
            $left[] = [(string) $row[0], (string) $row[1]];
        }
        if (!empty($inv['external_order_id'])) {
            $left[] = ['Customer / marketplace ref.', (string) $inv['external_order_id']];
        }
        $right = [['Place of supply', (string) ($inv['place_of_supply'] ?? '—')], ['Supply', $intra ? 'Intra-state (CGST + SGST)' : ($inv['supply_type'] === 'inter_state' ? 'Inter-state (IGST)' : '—')],
            ['Reverse charge', 'No'], ['Currency', (string) $inv['currency']]];
        $y0 = $this->y;
        foreach ($left as $i => [$k, $v]) {
            $this->text(self::M, $y0 - $i * 12, $k, 8, false, '0.4 0.45 0.5');
            $this->text(self::M + 110, $y0 - $i * 12, $v, 8, true);
        }
        foreach ($right as $i => [$k, $v]) {
            $this->text(310, $y0 - $i * 12, $k, 8, false, '0.4 0.45 0.5');
            $this->text(400, $y0 - $i * 12, $v, 8, true);
        }
        $this->y = $y0 - max(count($left), count($right)) * 12 - 6;
        $this->rule(0.4);

        // Bill to / ship to
        $this->y -= 13;
        $this->text(self::M, $this->y, 'BILL TO', 7.5, true, $this->accent);
        $this->text(310, $this->y, 'SHIP TO', 7.5, true, $this->accent);
        $this->y -= 12;
        $billLines = array_merge([trim(($cus['business_name'] ?? '') !== '' ? $cus['business_name'] : ($cus['name'] ?? ''))], $this->address($bill), !empty($cus['gstin']) ? ['GSTIN: ' . $cus['gstin']] : ['Unregistered (B2C)']);
        $shipLines = $ship !== [] ? array_merge([(string) ($ship['contact_name'] ?? '') ?: (string) ($cus['name'] ?? '')], $this->address($ship)) : ['Same as billing address'];
        $rows = max(count($billLines), count($shipLines));
        for ($i = 0; $i < $rows; $i++) {
            if (isset($billLines[$i])) {
                $this->text(self::M, $this->y - $i * 11, $this->fit($billLines[$i], 260, 8), 8, $i === 0);
            }
            if (isset($shipLines[$i])) {
                $this->text(310, $this->y - $i * 11, $this->fit($shipLines[$i], 250, 8), 8, $i === 0);
            }
        }
        $this->y -= $rows * 11 + 8;

        // Items
        $cols = $intra
            ? [['#', 16, 'L'], ['Item', 140, 'L'], ['HSN/SAC', 42, 'L'], ['Qty', 38, 'R'], ['Rate', 50, 'R'], ['Disc.', 40, 'R'], ['Taxable', 54, 'R'], ['CGST', 48, 'R'], ['SGST', 48, 'R'], ['Total', 47, 'R']]
            : [['#', 16, 'L'], ['Item', 158, 'L'], ['HSN/SAC', 44, 'L'], ['Qty', 40, 'R'], ['Rate', 54, 'R'], ['Disc.', 42, 'R'], ['Taxable', 58, 'R'], ['IGST', 56, 'R'], ['Total', 55, 'R']];
        $this->tableHeader($cols);
        foreach ($items as $it) {
            $split = [];
            foreach ($taxes[(int) $it['id']] ?? [] as $t) {
                $split[$t['tax_type']] = $t;
            }
            $tx = static fn (string $k): string => isset($split[$k]) ? Money::format(Money::fromDb($split[$k]['amount']), '') . "\n@" . Percent::format(Percent::fromDb($split[$k]['rate'])) : '—';
            $name = $it['product_name'] . ($it['sku'] ? "\nSKU " . $it['sku'] : '') . (isset($split['cess']) ? "\nCess " . Money::format(Money::fromDb($split['cess']['amount']), '') : '')
                . ($it['tax_applicability'] !== 'taxable' ? "\n" . ucfirst(str_replace('_', ' ', (string) $it['tax_applicability'])) : '');
            $cells = [(string) $it['line_no'], $name, (string) ($it['hsn_code'] ?? ''), Qty::format(Qty::fromDb($it['quantity'])) . ' ' . $it['unit'], Money::format(Money::fromDb($it['unit_price']), ''),
                Money::fromDb($it['discount_amount']) > 0 ? Money::format(Money::fromDb($it['discount_amount']), '') : '—', Money::format(Money::fromDb($it['taxable_value']), '')];
            $cells = array_merge($cells, $intra ? [$tx('cgst'), $tx('sgst')] : [$tx('igst')], [Money::format(Money::fromDb($it['line_total']), '')]);
            $this->tableRow($cols, $cells);
        }
        $this->y -= 4;

        // Totals
        $tot = [['Taxable value', $inv['taxable_total']]];
        if ($intra) {
            $tot[] = ['CGST', $inv['cgst_total']];
            $tot[] = ['SGST / UTGST', $inv['sgst_total']];
        } else {
            $tot[] = ['IGST', $inv['igst_total']];
        }
        if (Money::fromDb($inv['cess_total']) !== 0) {
            $tot[] = ['Cess', $inv['cess_total']];
        }
        if (Money::fromDb($inv['shipping_charges']) !== 0) {
            $tot[] = ['Shipping charges', $inv['shipping_charges']];
        }
        if (Money::fromDb($inv['other_charges']) !== 0) {
            $tot[] = ['Other charges', $inv['other_charges']];
        }
        if (Money::fromDb($inv['round_off']) !== 0) {
            $tot[] = ['Round-off', $inv['round_off']];
        }
        $need = count($tot) * 13 + 70;
        $this->ensure($need);
        $yT = $this->y;
        foreach ($tot as $i => [$k, $v]) {
            $this->text(370, $yT - 10 - $i * 13, $k, 8.5);
            $val = Money::format(Money::fromDb($v), '');
            $this->text(self::W - self::M - $this->f->width($val, 8.5), $yT - 10 - $i * 13, $val, 8.5);
        }
        $yG = $yT - 10 - count($tot) * 13 - 6;
        $this->ops .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $this->accent, 362.0, $yG - 6, self::W - self::M - 362, 18.0);
        $this->text(370, $yG, $lbl['total'], 9.5, true, '1 1 1');
        $g = Money::format(Money::fromDb($inv['grand_total']), '');
        $this->text(self::W - self::M - 4 - $this->f->width($g, 9.5), $yG, $g, 9.5, true, '1 1 1');
        // Amount in words and tax in words on the left
        $this->text(self::M, $yT - 10, 'Amount in words', 7.5, true, $this->accent);
        $wy = $yT - 22;
        foreach ($this->wrap(AmountInWords::inr(Money::fromDb($inv['grand_total'])), 310, 8) as $l) {
            $this->text(self::M, $wy, $l, 8);
            $wy -= 11;
        }
        if (Money::fromDb($inv['tax_total']) > 0) {
            $wy -= 2;
            $this->text(self::M, $wy, 'Tax amount: ' . AmountInWords::inr(Money::fromDb($inv['tax_total'])), 7, false, '0.35 0.4 0.47');
            $wy -= 10;
        }
        $this->y = min($wy, $yG - 14) - 6;

        // Bank details, terms, signature
        $bank = $tpl['bank'] ?? null;
        $terms = trim((string) ($inv['terms'] ?? ''));
        $this->ensure(110);
        $this->rule(0.4);
        $yB = $this->y - 12;
        $ly = $yB;
        if (is_array($bank) && $bank !== []) {
            $this->text(self::M, $ly, 'Bank details for payment', 7.5, true, $this->accent);
            $ly -= 11;
            foreach (['Account name' => $bank['holder'] ?? '', 'Bank' => trim(($bank['bank_name'] ?? '') . (!empty($bank['branch']) ? ', ' . $bank['branch'] : '')), 'Account No.' => $bank['account_number'] ?? '', 'IFSC' => $bank['ifsc'] ?? ''] as $k => $v) {
                $this->text(self::M, $ly, $k, 7.5, false, '0.4 0.45 0.5');
                $this->text(self::M + 70, $ly, (string) $v, 7.5, true);
                $ly -= 10;
            }
            $ly -= 4;
        }
        if ($terms !== '') {
            $this->text(self::M, $ly, 'Terms and conditions', 7.5, true, $this->accent);
            $ly -= 10;
            foreach (array_slice($this->wrap($terms, 320, 7), 0, 8) as $l) {
                $this->text(self::M, $ly, $l, 7, false, '0.3 0.35 0.4');
                $ly -= 9;
            }
        }
        if (!empty($inv['notes'])) {
            $ly -= 2;
            foreach (array_slice($this->wrap('Note: ' . $inv['notes'], 320, 7), 0, 4) as $l) {
                $this->text(self::M, $ly, $l, 7, false, '0.3 0.35 0.4');
                $ly -= 9;
            }
        }
        if ((int) ($tpl['show_signature'] ?? 1) === 1) {
            $for = 'For ' . ($sup['legal_name'] ?? '');
            $this->text(self::W - self::M - $this->f->width($this->f->enc($this->fit($for, 200, 8)), 8), $yB, $this->fit($for, 200, 8), 8, true);
            $this->ops .= sprintf("0.6 0.63 0.68 RG 0.5 w %.2F %.2F m %.2F %.2F l S\n", self::W - self::M - 170, $yB - 46, self::W - self::M, $yB - 46);
            $lab = (string) ($tpl['signature_label'] ?? 'Authorised Signatory');
            $this->text(self::W - self::M - $this->f->width($this->f->enc($lab), 7.5), $yB - 56, $lab, 7.5);
            $ly = min($ly, $yB - 62);
        }
        $this->y = $ly - 6;
        if (!empty($tpl['footer_note'])) {
            $this->ensure(14);
            $this->text(self::M, $this->y, (string) $tpl['footer_note'], 7, false, '0.4 0.45 0.5');
        }
        $this->pages[] = $this->ops;
        return $this->assemble($inv, $draft, (string) ($sup['legal_name'] ?? ''));
    }

    // ---------------------------------------------------------------- layout helpers

    private function newPage(): void
    {
        if ($this->ops !== '') {
            $this->pages[] = $this->ops;
        }
        $this->ops = '';
        $this->y = self::H - self::M;
    }

    private function ensure(float $space): void
    {
        if ($this->y - $space < self::M + 20) {
            $this->newPage();
        }
    }

    private function rule(float $w = 0.4, string $rgb = '0.85 0.87 0.9'): void
    {
        $this->ops .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb, $w, self::M, $this->y, self::W - self::M, $this->y);
    }

    /** @param list<array{0: string, 1: float, 2: string}> $cols */
    private function tableHeader(array $cols): void
    {
        $this->ensure(40);
        $this->ops .= sprintf("0.94 0.96 0.99 rg %.2F %.2F %.2F %.2F re f\n", self::M, $this->y - 16, self::W - 2 * self::M, 16.0);
        $x = self::M;
        foreach ($cols as [$label, $w, $a]) {
            $tx = $a === 'R' ? $x + $w - 3 - $this->f->width($label, 7.5) : $x + 3;
            $this->text($tx, $this->y - 11, $label, 7.5, true);
            $x += $w;
        }
        $this->y -= 16;
    }

    /** @param list<array{0: string, 1: float, 2: string}> $cols @param list<string> $cells */
    private function tableRow(array $cols, array $cells): void
    {
        $wrapped = [];
        $lines = 1;
        foreach ($cols as $i => [, $w]) {
            $parts = [];
            foreach (explode("\n", (string) $cells[$i]) as $seg) {
                foreach ($this->wrap($seg, $w - 6, 7.5) as $l) {
                    $parts[] = $l;
                }
            }
            $wrapped[$i] = array_slice($parts, 0, 6);
            $lines = max($lines, count($wrapped[$i]));
        }
        $h = $lines * 9.5 + 6;
        if ($this->y - $h < self::M + 20) {
            $this->newPage();
            $this->tableHeader($cols);
        }
        $x = self::M;
        foreach ($cols as $i => [, $w, $a]) {
            foreach ($wrapped[$i] as $k => $l) {
                $size = $k === 0 ? 7.5 : 6.5;
                $tx = $a === 'R' ? $x + $w - 3 - $this->f->width($this->f->enc($l), $size) : $x + 3;
                $this->text($tx, $this->y - 10 - $k * 9.5, $l, $size, $k === 0 && $i === 1, $k === 0 ? '0.06 0.09 0.16' : '0.4 0.45 0.5');
            }
            $x += $w;
        }
        $this->y -= $h;
        $this->ops .= sprintf("0.89 0.91 0.94 RG 0.4 w %.2F %.2F m %.2F %.2F l S\n", self::M, $this->y, self::W - self::M, $this->y);
    }

    /** @param array<string, mixed> $a @return list<string> */
    private function address(array $a): array
    {
        $out = [];
        foreach ([$a['line1'] ?? null, $a['line2'] ?? null] as $l) {
            if (trim((string) $l) !== '') {
                $out[] = (string) $l;
            }
        }
        $city = trim(implode(', ', array_filter([$a['city'] ?? null, isset($a['state_name']) ? $a['state_name'] . (isset($a['state_code']) ? ' (' . $a['state_code'] . ')' : '') : null, $a['pin_code'] ?? null])));
        if ($city !== '') {
            $out[] = $city;
        }
        return $out;
    }

    /** @return list<string> */
    private function wrap(string $s, float $max, float $size): array
    {
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
        if ($s === '') {
            return [''];
        }
        $out = [];
        $line = '';
        foreach (explode(' ', $s) as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($this->f->width($this->f->enc($try), $size) <= $max) {
                $line = $try;
                continue;
            }
            if ($line !== '') {
                $out[] = $line;
            }
            $line = $this->fit($word, $max, $size);
        }
        $out[] = $line;
        return $out;
    }

    private function fit(string $s, float $max, float $size): string
    {
        if ($this->f->width($this->f->enc($s), $size) <= $max) {
            return $s;
        }
        while ($s !== '' && $this->f->width($this->f->enc($s . '...'), $size) > $max) {
            $s = mb_substr($s, 0, -1);
        }
        return $s . '...';
    }

    private function text(float $x, float $y, string $s, float $size, bool $bold = false, string $rgb = '0.06 0.09 0.16'): void
    {
        $s = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $this->f->enc($s));
        $this->ops .= sprintf("BT %s rg /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $rgb, $bold ? 'F2' : 'F1', $size, $x, $y, $s);
    }

    /** @param array<string, mixed> $inv */
    private function assemble(array $inv, bool $draft, string $supplier): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>', 5 => '<< /Type /ExtGState /ca 0.12 >>'];
        $kids = [];
        $total = count($this->pages);
        foreach ($this->pages as $i => $content) {
            if ($draft) {
                $content = sprintf("q /GS1 gs 0.85 0.1 0.1 rg BT /F2 54 Tf 0.7071 0.7071 -0.7071 0.7071 120 230 Tm (%s) Tj ET Q\n", $this->labels['draft'] ?? 'DRAFT - NOT A VALID INVOICE') . $content;
            }
            $footer = ($inv['invoice_number'] ?? 'Draft ' . strtolower($this->labels['doc'] ?? 'invoice')) . ' - ' . $supplier;
            $content .= sprintf("BT 0.5 0.55 0.6 rg /F1 7 Tf %.2F 20 Td (%s) Tj ET\n", self::M, str_replace(['(', ')', '\\'], ['\\(', '\\)', '\\\\'], $this->f->enc($footer)));
            $label = 'Page ' . ($i + 1) . ' of ' . $total;
            $content .= sprintf("BT 0.5 0.55 0.6 rg /F1 7 Tf %.2F 20 Td (%s) Tj ET\n", self::W - self::M - $this->f->width($label, 7), $label);
            $cid = 6 + $i * 2;
            $pid = $cid + 1;
            $objects[$cid] = '<< /Length ' . strlen($content) . " >>\nstream\n{$content}\nendstream";
            $objects[$pid] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /ExtGState << /GS1 5 0 R >> >> /Contents ' . $cid . ' 0 R >>';
            $kids[] = "{$pid} 0 R";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        $objects[$max = max(array_keys($objects)) + 1] = '<< /Title (' . str_replace(['(', ')', '\\'], ['\\(', '\\)', '\\\\'], $this->f->enc(($draft ? 'Draft ' . strtolower($this->labels['doc'] ?? 'invoice') : ($this->labels['doc'] ?? 'Invoice') . ' ' . ($inv['invoice_number'] ?? '')))) . ') /Producer (Business ERP) >>';
        ksort($objects);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        return $out . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info {$max} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private static function rgb(string $hex): string
    {
        if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) {
            return '0.11 0.31 0.85';
        }
        return sprintf('%.3F %.3F %.3F', hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255);
    }

    private static function date(string $d): string
    {
        $t = strtotime($d);
        return $t !== false ? date('d M Y', $t) : $d;
    }
}
