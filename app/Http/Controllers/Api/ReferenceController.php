<?php

namespace App\Http\Controllers\Api;

use App\Enums\TicketStatus;
use App\Http\Controllers\Controller;
use App\Models\ServicePackage;
use App\Models\TicketCategory;
use Illuminate\Http\JsonResponse;

/**
 * Pick-lists another application needs to read tickets: statuses with their labels, complaint
 * categories and internet packages.
 */
class ReferenceController extends Controller
{
    public function statuses(): JsonResponse
    {
        return response()->json(['data' => collect(TicketStatus::cases())->map(fn (TicketStatus $status) => [
            'value' => $status->value,
            'label' => $status->label(),
            'kind' => $status->kind()->value,
            'is_final' => $status->isFinal(),
        ])]);
    }

    public function ticketCategories(): JsonResponse
    {
        return response()->json(['data' => TicketCategory::query()->ordered()->get(['name', 'active'])]);
    }

    public function packages(): JsonResponse
    {
        return response()->json(['data' => ServicePackage::query()->ordered()->get(['name', 'active'])]);
    }
}
