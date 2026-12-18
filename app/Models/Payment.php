<?php
namespace App\Models;
class Payment extends BaseModel {
    public function scopeForInvoiceIds(
        \Illuminate\Database\Eloquent\Builder $query,
        iterable $invoiceIds
    ): \Illuminate\Database\Eloquent\Builder {
        $ids = [];

        foreach ($invoiceIds as $id) {
            if (
                (!is_int($id) && !is_string($id))
                || preg_match('/^[1-9][0-9]*$/D', (string) $id) !== 1
            ) {
                throw new \InvalidArgumentException(
                    'Canonical invoice IDs required.'
                );
            }

            $ids[] = (string) $id;
        }

        $ids = array_values(array_unique($ids, SORT_STRING));

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        $cast = match (
            $query->getModel()->getConnection()->getDriverName()
        ) {
            'mysql' => 'BINARY',
            'sqlite' => 'BLOB',
            default => throw new \RuntimeException(
                'Unsupported invoice identifier driver.'
            ),
        };

        $placeholders = implode(', ', array_fill(
            0, count($ids), "CAST(? AS {$cast})"
        ));

        return $query
            ->whereIn('payments.invoice_id', $ids)
            ->whereRaw(
                "CAST(payments.invoice_id AS {$cast}) IN ({$placeholders})",
                $ids
            );
    }

 }
