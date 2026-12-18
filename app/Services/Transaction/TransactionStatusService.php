<?php

namespace App\Services\Transaction;

use App\Enums\StatusEnum;
use App\Models\Recharge;
use App\Models\Status;
use App\Models\Transaction;
use App\Services\Wave\WaveCheckoutService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Indique si une transaction est effectuée (true) ou non (false).
 *
 * - `performed` en base : true, sans appel externe.
 * - `pending` avec un rechargement Wave en attente : interroge Wave.
 *   Paiement confirmé : le rechargement et la transaction passent à
 *   `performed` (les crédits sont alors comptés et la facture est générée
 *   par TransactionObserver), et la réponse est true.
 *   Session expirée ou annulée : le rechargement passe à `failed` et la
 *   transaction reste `pending` (un nouveau rechargement reste possible).
 * - Tout autre cas (annulée, rejetée, échouée, sans rechargement) : false.
 */
class TransactionStatusService
{
    public function __construct(private WaveCheckoutService $wave)
    {
    }

    public function isPerformed(Transaction $transaction, bool $syncWithWave = true): bool
    {
        $performedId = $this->statusId(StatusEnum::PERFORMED);

        if ((int) $transaction->status_id === $performedId) {
            return true;
        }

        if (! $syncWithWave || (int) $transaction->status_id !== $this->statusId(StatusEnum::PENDING)) {
            return false;
        }

        $recharge = Recharge::where('transaction_id', $transaction->id)
            ->where('status_id', $this->statusId(StatusEnum::PENDING))
            ->latest('id')
            ->first();

        if (! $recharge) {
            return false;
        }

        return $this->syncWithWave($transaction, $recharge);
    }

    private function syncWithWave(Transaction $transaction, Recharge $recharge): bool
    {
        try {
            $response = $this->wave->searchCheckoutSessions($recharge->reference);
        } catch (\Throwable $e) {
            Log::warning('Wave search failed', ['recharge' => $recharge->reference, 'error' => $e->getMessage()]);

            return false;
        }

        $session = $response->successful() ? $response->json('result.0') : null;

        if (! $session) {
            return false;
        }

        $checkout = $session['checkout_status'] ?? null;
        $payment = $session['payment_status'] ?? null;

        if ($checkout === 'complete' && $payment === 'succeeded') {
            $performedId = $this->statusId(StatusEnum::PERFORMED);
            $userId = auth()->id();

            DB::transaction(function () use ($transaction, $recharge, $performedId, $userId) {
                $recharge->update(['status_id' => $performedId, 'updated_by' => $userId ?? $recharge->updated_by]);
                $transaction->update(['status_id' => $performedId, 'updated_by' => $userId ?? $transaction->updated_by]);
            });

            return true;
        }

        if ($checkout === 'expired' || $payment === 'cancelled') {
            $recharge->update([
                'status_id' => $this->statusId(StatusEnum::FAILED),
                'updated_by' => auth()->id() ?? $recharge->updated_by,
            ]);
        }

        // Paiement encore en cours (open / processing).
        return false;
    }

    private function statusId(StatusEnum $status): int
    {
        static $cache = [];

        return $cache[$status->value] ??= (int) Status::where('code', $status->value)->value('id');
    }
}
