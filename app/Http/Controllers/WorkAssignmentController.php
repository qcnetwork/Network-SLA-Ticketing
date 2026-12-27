<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\VisitListService;
use App\Services\WorkAssignmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Who does what today (pembagian pekerjaan), per crew, as ready-to-send text for the technicians' chat group.
 */
class WorkAssignmentController extends Controller
{
    public function index(VisitListService $visits): View
    {
        $crews = $visits->crews();
        $busy = $crews->flatMap(fn (array $crew) => explode('-', $crew['key']))->all();

        return view('complaints.assignments', [
            'crews' => $crews,
            'idle' => User::technicians()->whereNotIn('id', $busy)->pluck('name'),
            'waiting' => Ticket::query()->whereIn('status', VisitListService::WAITING)->count(),
            'notice' => (string) Setting::read('assignment_notice'),
            'notes' => (string) Setting::read('assignment_notes'),
        ]);
    }

    /**
     * Teams side by side with the jobs still to be divided. After a refused save the arrangement comes back.
     */
    public function board(Request $request, WorkAssignmentService $assignments): View
    {
        $previous = json_decode((string) $request->old('board'), true);

        return view('complaints.teams', $assignments->board(is_array($previous) ? $previous : null));
    }

    public function saveBoard(Request $request, WorkAssignmentService $assignments): RedirectResponse
    {
        $request->validate(['board' => ['required', 'json', 'max:200000']]);
        $board = Validator::make((array) json_decode($request->input('board'), true), [
            'teams' => ['present', 'array', 'max:30'],
            'teams.*.name' => ['nullable', 'string', 'max:200'],
            'teams.*.technician_ids' => ['present', 'array', 'max:20'],
            'teams.*.technician_ids.*' => ['integer'],
            'teams.*.jobs' => ['present', 'array'],
            'teams.*.jobs.*' => ['string', 'max:50'],
            'pool' => ['present', 'array'],
            'pool.*' => ['string', 'max:50'],
            'states' => ['present', 'array'],
            'states.*' => ['string', 'max:255'],
        ])->validate();

        ['moved' => $moved, 'errors' => $errors] = $assignments->save($board, $request->user());
        $message = $moved ? "{$moved} pekerjaan berhasil dibagi" : 'Susunan tim disimpan';

        // The rest went through, so the board is made afresh rather than from what was sent.
        return $errors
            ? redirect()->route('complaints.teams')->withErrors($errors)->with($moved ? ['success' => $message] : [])
            : redirect()->route('complaints.assignments')->with('success', $message);
    }

    /**
     * The standing notes around the list, the same for everyone who posts it.
     */
    public function updateNotes(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'notice' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        Setting::write([
            'assignment_notice' => $data['notice'] ?? '',
            'assignment_notes' => str_replace("\r\n", "\n", $data['notes'] ?? ''),
        ]);

        return redirect()->route('complaints.assignments')->with('success', 'Catatan pembagian berhasil disimpan');
    }
}
