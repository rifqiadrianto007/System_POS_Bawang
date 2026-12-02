<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreStockAdditionRequest;
use App\Http\Requests\UpdateStockAdditionRequest;
use App\Http\Resources\StockAdditionResource;
use App\Services\StockAdditionService;
use App\Services\StockAdditionHistoryService;
use App\Models\StockAddition;
use Illuminate\Http\JsonResponse;
use LogicException;

class StockAdditionController extends Controller
{
    public function index(): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        return StockAdditionResource::collection(StockAddition::query()->with(['product', 'purchase'])
            ->orderByDesc('added_at')->orderByDesc('id')->get());
    }

    public function store(StoreStockAdditionRequest $request, StockAdditionService $service): JsonResponse
    {
        try {
            return (new StockAdditionResource($service->create($request->validated(), $request->user()->id)))
                ->response()->setStatusCode(201);
        } catch (LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function update(UpdateStockAdditionRequest $request, StockAddition $stockAddition, StockAdditionHistoryService $service): JsonResponse
    {
        try {
            return (new StockAdditionResource($service->update($stockAddition, $request->validated(), $request->user()->id)))->response();
        } catch (LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function destroy(StockAddition $stockAddition, StockAdditionHistoryService $service, \Illuminate\Http\Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'owner', 403);
        try {
            $service->delete($stockAddition, $request->user()->id);
            return response()->json(['message' => 'Riwayat tambah stok dihapus.']);
        } catch (LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }
}
