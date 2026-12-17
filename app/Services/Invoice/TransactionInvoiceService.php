<?php

namespace App\Services\Invoice;

use App\Enums\StatusEnum;
use App\Jobs\GenerateInvoicePdfJob;
use App\Models\Invoice;
use App\Models\Recharge;
use App\Models\Status;
use App\Models\Transaction;
use App\Support\UniqueReference;
use Carbon\Carbon;

/**
 * Génère la facture de vente d'une transaction effectuée.
 *
 * Appelé par TransactionObserver dès qu'une transaction passe au statut
 * `performed`. Idempotent : une transaction n'a qu'une facture de vente
 * non annulée.
 */
class TransactionInvoiceService
{
    public function generateFor(Transaction $transaction): ?Invoice
    {
        $performedId = Status::where('code', StatusEnum::PERFORMED)->value('id');

        if ((int) $transaction->status_id !== (int) $performedId) {
            return null;
        }

        $cancelledId = Status::where('code', StatusEnum::CANCELLED)->value('id');

        $exists = Invoice::where('transaction_id', $transaction->id)
            ->where('type', 'sale')
            ->where(fn ($q) => $q->whereNull('status_id')->orWhere('status_id', '!=', $cancelledId))
            ->exists();

        if ($exists) {
            return null;
        }

        $userId = auth()->id() ?? $transaction->updated_by ?? $transaction->created_by;
        $quantity = (int) ($transaction->quantity ?? 0);

        $invoice = Invoice::create([
            'reference' => UniqueReference::for(Invoice::class, 'F'.date('Y_mdH_is'), '_'),
            'date' => Carbon::today()->toDateString(),
            'object' => "Achat de {$quantity} crédit(s) - transaction {$transaction->reference}",
            'transaction_id' => $transaction->id,
            'type' => 'sale',
            'payment_method' => $this->paymentMethod($transaction),
            'template' => 'B2C',
            'is_fne' => false,
            'status_id' => Status::where('code', StatusEnum::ACTIVE)->value('id'),
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        dispatch(new GenerateInvoicePdfJob($invoice))->afterCommit();

        return $invoice;
    }

    /**
     * Mobile money si la transaction a été réglée par un rechargement Wave,
     * espèces sinon (valeur par défaut de la table).
     */
    private function paymentMethod(Transaction $transaction): string
    {
        return Recharge::where('transaction_id', $transaction->id)->exists() ? 'mobile-money' : 'cash';
    }
}
