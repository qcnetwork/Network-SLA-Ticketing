<?php

namespace App\Http\Controllers;

use App\Enums\TicketStatus;
use App\Services\VisitListService;
use Illuminate\View\View;

/**
 * The list of visits as ready-to-send text for the technicians' chat group.
 */
class VisitListController extends Controller
{
    public function __invoke(VisitListService $visits): View
    {
        $entries = $visits->entries();

        return view('complaints.visits', [
            'entries' => $entries,
            'groups' => collect([TicketStatus::ANTRIAN_TEKNISI, TicketStatus::PERBAIKAN, TicketStatus::PENDING, TicketStatus::GAMAS])
                ->filter(fn (TicketStatus $status) => $entries->contains('group', $status->value)),
            'heading' => 'LIST VISIT TEKNISI - '.now()->translatedFormat('l, j M Y'),
        ]);
    }
}
