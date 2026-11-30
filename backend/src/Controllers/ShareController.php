<?php

declare(strict_types=1);

namespace Sacco\Controllers;

use Sacco\Database;
use Sacco\Http\Request;
use Sacco\Http\Response;
use Sacco\Support\Audit;
use Sacco\Support\Money;
use Sacco\Support\Settings;
use Sacco\Support\Shares;

/**
 * The price of one share over time. A share is always one whole share, whatever it cost: shares
 * bought while the price was 20,000 count the same as shares bought at 40,000. When the price
 * changes, the office adds the new price and the date it starts; shares bought from that date count
 * at the new price, and everything already bought is untouched.
 */
final class ShareController
{
    /** GET /api/share-prices - the price history, newest first, and the price today. */
    public function index(Request $request): never
    {
        $db = Database::tenant();
        $rows = $db->query('SELECT effective_from, price, note FROM share_prices ORDER BY effective_from DESC')->fetchAll();
        Response::ok([
            'prices' => array_map(fn ($r) => [
                'effective_from' => $r['effective_from'],
                'price' => Money::toDecimal((int) $r['price']),
                'note' => $r['note'],
            ], $rows),
            'current' => Money::toDecimal(Shares::currentPrice($db)),
        ]);
    }

    /** POST /api/share-prices { effective_from, price, note } - add or change a price from a date. */
    public function save(Request $request): never
    {
        $from = trim((string) $request->input('effective_from', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !strtotime($from)) {
            Response::error('Give the date the price starts, like 2025-04-01.', 422);
        }
        $price = Money::parse($request->input('price', ''));
        if ($price === null || $price <= 0) {
            Response::error('Give the price of one share from that date.', 422);
        }
        $note = mb_substr(trim((string) $request->input('note', '')), 0, 120) ?: null;

        $db = Database::tenant();
        $db->prepare('INSERT INTO share_prices (effective_from, price, note) VALUES (?, ?, ?)
                      ON DUPLICATE KEY UPDATE price = VALUES(price), note = VALUES(note)')
            ->execute([$from, $price, $note]);

        $this->afterChange($db);
        Audit::log('share_price.set', null, null, ['from' => $from, 'price' => Money::toDecimal($price)]);
        $this->index($request);
    }

    /** POST /api/share-prices/delete { effective_from } - remove a price change (not the last one). */
    public function remove(Request $request): never
    {
        $from = trim((string) $request->input('effective_from', ''));
        $db = Database::tenant();
        if ((int) $db->query('SELECT COUNT(*) FROM share_prices')->fetchColumn() <= 1) {
            Response::error('Keep at least one price.', 422);
        }
        $db->prepare('DELETE FROM share_prices WHERE effective_from = ?')->execute([$from]);
        $this->afterChange($db);
        Audit::log('share_price.removed', null, null, ['from' => $from]);
        $this->index($request);
    }

    /** Keep the "price today" setting in step, and recount everyone's shares. */
    private function afterChange(\PDO $db): void
    {
        // The share_price setting mirrors today's price, so buying new shares uses it.
        Settings::set('share_price', Money::toDecimal(Shares::currentPrice($db)));
        Shares::rebuildAll($db);
    }
}
