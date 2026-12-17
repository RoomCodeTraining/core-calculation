<?php

namespace App\Observers;

use App\Models\Transaction;
use App\Services\Invoice\TransactionInvoiceService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;

/**
 * Génère une facture quand une transaction devient « effectuée ».
 *
 * S'exécute après le commit SQL : les quittances créées dans la même
 * transaction (ex. OrderController::validate) existent déjà, et une
 * transaction annulée par rollback ne produit pas de facture.
 */
class TransactionObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private TransactionInvoiceService $invoices)
    {
    }

    public function saved(Transaction $transaction): void
    {
        if (! $transaction->wasRecentlyCreated && ! $transaction->wasChanged('status_id')) {
            return;
        }

        try {
            $this->invoices->generateFor($transaction);
        } catch (\Throwable $e) {
            // La facture ne doit jamais faire échouer la transaction : on journalise.
            Log::error('Invoice generation failed', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
