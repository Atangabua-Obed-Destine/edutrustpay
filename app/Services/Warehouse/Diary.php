<?php

namespace App\Services\Warehouse;

use App\Models\AuditLog;

/** What somebody did in a warehouse, as the activity record says it after their name. No amount: who reads the record may not see the money. */
final class Diary
{
    public static function sentence(AuditLog $entry): ?string
    {
        $v = (array) $entry->new_values;
        $n = (int) ($v['products'] ?? $v['added'] ?? 1);
        $say = fn (string $words) => trans_choice($words, $n, ['count' => $n] + array_map('strval', array_filter($v, 'is_scalar')));
        $supplier = empty($v['supplier']) ? '' : ' '.__('from :supplier', ['supplier' => $v['supplier']]);
        $why = empty($v['why']) ? '' : ': “'.$v['why'].'”';

        return match ($entry->action) {
            'warehouse.sent' => $say('{1}sent 1 product from :from to :to|[0,*]sent :count products from :from to :to'),
            'warehouse.refused' => __('refused the goods :to asked for from :from', ['from' => $v['from'] ?? '?', 'to' => $v['to'] ?? '?']),
            'warehouse.taken_back' => __('took back a delivery from :from to :to', ['from' => $v['from'] ?? '?', 'to' => $v['to'] ?? '?']),
            'warehouse.lost_on_road' => __('wrote off a delivery from :from to :to, lost on the road', ['from' => $v['from'] ?? '?', 'to' => $v['to'] ?? '?']),
            'warehouse.came_back' => __('entered goods that came back with the van, sent from :from to :to', ['from' => $v['from'] ?? '?', 'to' => $v['to'] ?? '?']),
            'warehouse.received' => __('received at :to the goods sent back by :from', ['from' => $v['from'] ?? '?', 'to' => $v['to'] ?? '?']),
            'warehouse.bought' => $say('{1}entered a purchase of 1 product|[0,*]entered a purchase of :count products').$supplier,
            'warehouse.opened' => $say('{1}entered the first stock of the warehouse: 1 product|[0,*]entered the first stock of the warehouse: :count products'),
            'warehouse.debt_entered' => __('entered what was owed to :supplier from before', ['supplier' => $v['supplier'] ?? '?']),
            'warehouse.paid' => __('entered a payment to :supplier', ['supplier' => $v['supplier'] ?? '?']),
            'warehouse.payment_cancelled' => __('cancelled a payment to :supplier', ['supplier' => $v['supplier'] ?? '?']).$why,
            'warehouse.purchase_corrected' => __('corrected :product in a purchase', ['product' => $v['product'] ?? '?']).$supplier,
            'warehouse.purchase_cancelled' => __('cancelled a purchase').$supplier.$why,
            'warehouse.supplier_added' => __('added the supplier :supplier', ['supplier' => $v['supplier'] ?? '?']),
            'warehouse.count_started' => __('started counting the warehouse'),
            'warehouse.counted' => $say('{1}closed a count of the warehouse: 1 product|[0,*]closed a count of the warehouse: :count products').', '.trans_choice('{0}no difference|{1}1 difference|[2,*]:count differences', (int) ($v['differences'] ?? 0)),
            'warehouse.loss' => $say('{1}wrote off a loss of 1 product|[0,*]wrote off a loss of :count products'),
            'warehouse.product_added' => __('added :product to the product list', ['product' => $v['product'] ?? '?']),
            'warehouse.product_changed' => __('changed :product in the product list', ['product' => $v['product'] ?? '?']),
            'warehouse.products_imported' => __('brought products of :branch into the product list', ['branch' => $v['branch'] ?? '?']),
            'warehouse.matched' => __('said that :code of :branch is :product', ['code' => $v['code'] ?? '?', 'branch' => $v['branch'] ?? '?', 'product' => $v['product'] ?? '?']),
            'warehouse.unmatched' => __('undid the match of :code of :branch with :product', ['code' => $v['code'] ?? '?', 'branch' => $v['branch'] ?? '?', 'product' => $v['product'] ?? '?']),
            'role.given_warehouse' => __('gave a role the rights of the warehouse, when it was added to this console'),
            default => null,
        };
    }
}
