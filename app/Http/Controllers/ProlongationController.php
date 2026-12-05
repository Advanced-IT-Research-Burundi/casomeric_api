<?php

namespace App\Http\Controllers;

use App\Models\Credit;
use App\Models\Prolongation;
use App\Services\ProlongationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Credit extensions: the member (or staff) asks, an admin or a responsable decides.
 * The computation is in ProlongationService.
 */
class ProlongationController extends Controller
{
    /** Extension requests of one credit (staff, or the member the credit belongs to). */
    public function index(Credit $credit)
    {
        if ($error = $this->denyUnlessStaffOrOwner($credit)) {
            return $error;
        }

        return sendResponse(
            $credit->prolongations()->with(['demandeur:id,name', 'traitePar:id,name'])->get(),
            'Demandes de prolongation récupérées avec succès.'
        );
    }

    /** Pending requests, for staff. */
    public function enAttente()
    {
        if ($error = $this->denyUnlessStaff()) {
            return $error;
        }

        return sendResponse(
            Prolongation::with(['credit', 'demandeur:id,name'])->where('statut', 'en_attente')->latest()->get(),
            'Demandes de prolongation en attente.'
        );
    }

    /** Ask for an extension. The expected extra cost is stored with the request. */
    public function store(Request $request, Credit $credit, ProlongationService $service)
    {
        if ($error = $this->denyUnlessStaffOrOwner($credit)) {
            return $error;
        }

        $data = $request->validate([
            'mois_supplementaires' => 'required|integer|min:1|max:'.ProlongationService::MOIS_MAX,
            'motif' => 'nullable|string|max:1000',
        ], [
            'mois_supplementaires.required' => 'Indiquez de combien de mois prolonger le crédit.',
            'mois_supplementaires.min' => 'La prolongation doit être d\'au moins 1 mois.',
            'mois_supplementaires.max' => 'La prolongation ne peut pas dépasser '.ProlongationService::MOIS_MAX.' mois.',
        ]);

        $prolongation = $service->demander($credit, (int) $data['mois_supplementaires'], $data['motif'] ?? null, Auth::user());

        return sendResponse($prolongation, 'Demande de prolongation envoyée.', Response::HTTP_CREATED);
    }

    public function approuver(Request $request, Prolongation $prolongation, ProlongationService $service)
    {
        if ($error = $this->denyUnlessDecider()) {
            return $error;
        }
        $request->validate(['commentaire' => 'nullable|string|max:1000']);

        $prolongation = $service->approuver($prolongation, Auth::user(), $request->input('commentaire'));

        return sendResponse($prolongation, 'Prolongation approuvée : l\'échéancier a été recalculé.');
    }

    public function rejeter(Request $request, Prolongation $prolongation, ProlongationService $service)
    {
        if ($error = $this->denyUnlessDecider()) {
            return $error;
        }
        $request->validate(['commentaire' => 'nullable|string|max:1000']);

        $prolongation = $service->rejeter($prolongation, Auth::user(), $request->input('commentaire'));

        return sendResponse($prolongation, 'Prolongation refusée.');
    }

    private function denyUnlessStaff()
    {
        if (! Auth::user()->hasRoles(['admin', 'gestionnaire', 'responsable'])) {
            return sendError("Vous n'avez pas la permission de voir ces demandes.", [], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    private function denyUnlessStaffOrOwner(Credit $credit)
    {
        $user = Auth::user();
        if (! $user->hasRoles(['admin', 'gestionnaire', 'responsable']) && $credit->membre?->user_id !== $user->id) {
            return sendError("Vous n'avez pas accès à ce crédit.", [], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /** Like the final approval of a credit: admin or responsable. */
    private function denyUnlessDecider()
    {
        if (! Auth::user()->hasRoles(['admin', 'responsable'])) {
            return sendError("Seul un administrateur ou un responsable peut décider d'une prolongation.", [], Response::HTTP_FORBIDDEN);
        }

        return null;
    }
}
