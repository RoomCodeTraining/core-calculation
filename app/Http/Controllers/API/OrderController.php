<?php

namespace App\Http\Controllers\API;

use App\Enums\ReceiptTypeEnum;
use App\Enums\StatusEnum;
use App\Enums\TransactionTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\CreateOrderRequest;
use App\Http\Requests\Order\RejectOrderRequest;
use App\Http\Requests\Order\UpdateOrderRequest;
use App\Http\Resources\Order\OrderResource;
use App\Models\Entity;
use App\Models\Order;
use App\Models\Receipt;
use App\Models\ReceiptType;
use App\Models\Status;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Support\UniqueReference;
use Carbon\Carbon;
use Essa\APIToolKit\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * @group Gestion des commandes de crédit
 *
 * APIs pour la gestion des commandes de crédit
 */
class OrderController extends Controller
{
    use ApiResponse;
    
    public function __construct()
    {

    }

    /**
     * Lister les commandes de crédit
     *
     * @authenticated
     */
    public function index(): AnonymousResourceCollection
    {
        $orders = Order::with(['entity', 'transactions', 'transactions.receipts', 'transactions.receipts.receiptType', 'validatedBy', 'cancelledBy', 'rejectedBy', 'status', 'createdBy', 'updatedBy', 'deletedBy'])
            ->accessibleBy(auth()->user())
            ->when(request()->filled('entity_id'), function ($query) {
                $query->where('entity_id', Entity::keyFromHashId(request()->entity_id));
            })
            ->when(request()->filled('validated_by'), function ($query) {
                $query->where('validated_by', User::keyFromHashId(request()->validated_by));
            })
            ->when(request()->filled('cancelled_by'), function ($query) {
                $query->where('cancelled_by', User::keyFromHashId(request()->cancelled_by));
            })
            ->when(request()->filled('rejected_by'), function ($query) {
                $query->where('rejected_by', User::keyFromHashId(request()->rejected_by));
            })
            ->when(request()->filled('status_id'), function ($query) {
                $query->where('status_id', Status::keyFromHashId(request()->status_id));
            })
            ->when(request()->filled('created_by'), function ($query) {
                $query->where('created_by', User::keyFromHashId(request()->created_by));
            })
            ->when(request()->filled('updated_by'), function ($query) {
                $query->where('updated_by', User::keyFromHashId(request()->updated_by));
            })
            ->when(request()->filled('deleted_by'), function ($query) {
                $query->where('deleted_by', User::keyFromHashId(request()->deleted_by));
            })
            ->useFilters()
            ->latest('created_at')
            ->dynamicPaginate();

        return OrderResource::collection($orders);
    }

    /**
     * Créer une commande de crédit
     *
     * @authenticated
     */
    public function store(CreateOrderRequest $request): JsonResponse
    {
        $order = Order::create([
            'reference' => UniqueReference::for(Order::class, 'ORD'.date('Y_mdH_is'), '_'),
            'quantity' => $request->quantity,
            'entity_id' => auth()->user()->entity_id,
            'created_by' => auth()->user()->id,
            'updated_by' => auth()->user()->id,
            'status_id' => $this->statusId(StatusEnum::PENDING),
        ]);

        return $this->responseCreated('Order created successfully', new OrderResource($order->load('entity', 'status', 'createdBy')));
    }

    /**
     * Afficher une commande de crédit
     *
     * @authenticated
     */
    public function show($id): JsonResponse
    {
        $order = Order::with('entity', 'transactions', 'transactions.receipts', 'transactions.receipts.receiptType', 'validatedBy', 'cancelledBy', 'rejectedBy', 'status', 'createdBy', 'updatedBy', 'deletedBy')->accessibleBy(auth()->user())->findOrFail(Order::keyFromHashId($id));
        return $this->responseSuccess(null, new OrderResource($order));
    }

    /**
     * Mettre à jour une commande de crédit
     *
     * @authenticated
     */
    public function update(UpdateOrderRequest $request, $id): JsonResponse
    {
        $order = $this->findAccessibleOrder($id);

        if (! $this->isPending($order)) {
            return $this->responseUnprocessable("Impossible de mettre à jour la commande de crédit", null);
        }

        $order->update([
            'quantity' => $request->quantity,
            'updated_by' => auth()->user()->id,
        ]);

        return $this->responseSuccess('Order updated Successfully', new OrderResource($order->load('entity', 'status', 'createdBy', 'updatedBy')));
    }

    /**
     * Valider une commande de crédit
     *
     * Crée une transaction de dépôt et un reçu de crédit.
     *
     * @authenticated
     */
    public function validate($id): JsonResponse
    {
        $orderId = $this->findAccessibleOrder($id)->id;

        $order = DB::transaction(function () use ($orderId) {
            // Verrou : deux validations simultanées ne peuvent pas créer deux dépôts.
            $order = Order::lockForUpdate()->find($orderId);

            if (! $order || ! $this->isPending($order)) {
                return null;
            }

            $userId = auth()->user()->id;

            $order->update([
                'status_id' => $this->statusId(StatusEnum::VALIDATED),
                'validated_by' => $userId,
                'validated_at' => Carbon::now(),
                'updated_by' => $userId,
            ]);

            ['amount_excluding_tax' => $amountExcludingTax, 'amount_tax' => $amountTax, 'amount' => $amount]
                = Order::computeAmounts($order->quantity);

            $transaction = Transaction::create([
                'reference' => UniqueReference::for(Transaction::class, 'TR-'.date('YmdHis')),
                'entity_id' => $order->entity_id,
                'order_id' => $order->id,
                'transaction_type_id' => TransactionType::where('code', TransactionTypeEnum::DEPOSIT)->firstOrFail()->id,
                'quantity' => $order->quantity,
                'amount' => $amount,
                'description' => 'Commande de crédit validée',
                'status_id' => $this->statusId(StatusEnum::PERFORMED),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            Receipt::create([
                'transaction_id' => $transaction->id,
                'receipt_type_id' => ReceiptType::where('code', ReceiptTypeEnum::CREDIT)->firstOrFail()->id,
                'amount_excluding_tax' => $amountExcludingTax,
                'amount_tax' => $amountTax,
                'amount' => $amount,
                'status_id' => $this->statusId(StatusEnum::ACTIVE),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            return $order;
        });

        if (! $order) {
            return $this->responseUnprocessable("Impossible de valider la commande de crédit", null);
        }

        return $this->responseSuccess('Order validated Successfully', new OrderResource($order->load('entity', 'status', 'transactions', 'validatedBy', 'createdBy', 'updatedBy')));
    }

    /**
     * Annuler une commande de crédit
     *
     * @authenticated
     */
    public function cancel(CancelOrderRequest $request, $id): JsonResponse
    {
        $order = $this->findAccessibleOrder($id);

        if (! $this->isPending($order)) {
            return $this->responseUnprocessable("Impossible d'annuler la commande de crédit", null);
        }

        $order->update([
            'status_id' => $this->statusId(StatusEnum::CANCELLED),
            'cancelled_by' => auth()->user()->id,
            'cancelled_at' => Carbon::now(),
            'cancellation_reason' => $request->cancellation_reason,
            'updated_by' => auth()->user()->id,
        ]);

        return $this->responseSuccess('Order canceled Successfully', new OrderResource($order->load('entity', 'status', 'cancelledBy', 'createdBy', 'updatedBy')));
    }

    /**
     * Rejeter une commande de crédit
     *
     * @authenticated
     */
    public function reject(RejectOrderRequest $request, $id): JsonResponse
    {
        $order = $this->findAccessibleOrder($id);

        if (! $this->isPending($order)) {
            return $this->responseUnprocessable("Impossible de rejeter la commande de crédit", null);
        }

        $order->update([
            'status_id' => $this->statusId(StatusEnum::REJECTED),
            'rejected_by' => auth()->user()->id,
            'rejected_at' => Carbon::now(),
            'rejection_reason' => $request->rejection_reason,
            'updated_by' => auth()->user()->id,
        ]);

        return $this->responseSuccess('Order rejected Successfully', new OrderResource($order->load('entity', 'status', 'rejectedBy', 'createdBy', 'updatedBy')));
    }

    private function findAccessibleOrder($hashId): Order
    {
        return Order::accessibleBy(auth()->user())->findOrFail(Order::keyFromHashId($hashId));
    }

    private function isPending(Order $order): bool
    {
        return (int) $order->status_id === $this->statusId(StatusEnum::PENDING);
    }

    private function statusId(StatusEnum $status): int
    {
        static $ids = [];

        return $ids[$status->value] ??= Status::where('code', $status)->firstOrFail()->id;
    }
}
