<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreCustomDocRequest;
use App\Http\Requests\Api\V1\UpdateCustomDocRequest;
use App\Models\CustomDoc;
use App\Services\DocumentApi\CustomDocCreator;
use App\Services\DocumentApi\DocumentCatalog;
use App\Services\DocumentApi\DocumentUpdater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomDocController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CustomDoc::query()->orderByDesc('id');

        DocumentCatalog::applySearch($query, (string) $request->query('q', ''), [
            'document_number',
            'client_company',
            'client_pic_name',
            'title',
        ]);

        foreach (['client_id', 'company_id'] as $column) {
            if (filled($request->query($column))) {
                $query->where($column, (int) $request->query($column));
            }
        }

        if (filled($request->query('status'))) {
            $query->where('status', (string) $request->query('status'));
        }

        $docs = $query
            ->limit(DocumentCatalog::limit($request))
            ->get()
            ->map(fn (CustomDoc $doc): array => DocumentCatalog::customDoc($doc));

        return response()->json(['data' => $docs]);
    }

    public function show(CustomDoc $customDoc): JsonResponse
    {
        return response()->json([
            'data' => DocumentCatalog::customDocDetail($customDoc),
        ]);
    }

    public function store(StoreCustomDocRequest $request, CustomDocCreator $creator): JsonResponse
    {
        return response()->json($creator->handle($request->validated()));
    }

    public function update(UpdateCustomDocRequest $request, CustomDoc $customDoc, DocumentUpdater $updater): JsonResponse
    {
        return response()->json($updater->customDoc($customDoc, $request->validated()));
    }
}
