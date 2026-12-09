<?php

namespace App\Http\Controllers;

use App\Models\{Announcement, Application, Evaluation, Institution, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ClosedAnnouncementReportController extends Controller
{
    private const HOLDER_PAGE_SIZES = [5, 10, 25, 50];
    private const HOLDER_NAME_RULES = ['required', 'string', 'max:150', 'regex:/^[^\p{C}\p{Zl}\p{Zp}]+$/u'];

    private function localInstitution(Request $request): ?Institution
    {
        $user = $request->user();

        return $user->hasRole('Admin') && !$user->hasAnyRole(['Super Admin', 'Admin Nacional'])
            ? $user->institution : null;
    }

    private function holderHistory(Institution $institution)
    {
        return DB::table('academic_office_holder_changes')
            ->where('institution_id', $institution->id)
            ->orderByDesc('id');
    }

    private function nationalHolderHistory()
    {
        return DB::table('national_academic_office_holder_changes')->orderByDesc('id');
    }

    public function updateAcademicOfficeHolder(Request $request)
    {
        $user = $request->user();
        $national = $user->hasAnyRole(['Super Admin', 'Admin Nacional']);
        $institution = $this->localInstitution($request);
        abort_unless($institution || $national, 403);
        $validated = $request->validate([
            'name' => self::HOLDER_NAME_RULES,
            'holder_institution_id' => [$national ? 'prohibited' : 'exclude'],
        ], [], ['holder_institution_id' => 'institución']);

        DB::transaction(function () use ($national, $institution, $validated) {
            if ($national) {
                if ($this->nationalHolderHistory()->lockForUpdate()->value('name') !== $validated['name']) {
                    $this->nationalHolderHistory()->insert(['name' => $validated['name'], 'created_at' => now()]);
                }

                return;
            }

            $institution = $institution->newQuery()->lockForUpdate()->findOrFail($institution->id);

            if ($this->holderHistory($institution)->value('name') !== $validated['name']) {
                DB::table('academic_office_holder_changes')->insert([
                    'institution_id' => $institution->id,
                    'name' => $validated['name'],
                    'created_at' => now(),
                ]);
            }
        }, 3);

        return back(303);
    }

    public function editAcademicOfficeHolder(Request $request, int $entry)
    {
        $validated = $request->validateWithBag('holderEdit', ['name' => self::HOLDER_NAME_RULES]);

        DB::transaction(function () use ($request, $entry, $validated) {
            $this->holderRecordForUpdate($request, $entry)->update(['name' => $validated['name']]);
        }, 3);

        return back(303);
    }

    public function deleteAcademicOfficeHolder(Request $request, int $entry)
    {
        $filters = $request->validate([
            'announcement_id' => ['nullable', 'integer', 'min:1'],
            'holder_search' => ['nullable', 'string', 'max:150'],
            'holder_rows' => ['nullable', 'integer', Rule::in(self::HOLDER_PAGE_SIZES)],
        ]);

        DB::transaction(function () use ($request, $entry) {
            $this->holderRecordForUpdate($request, $entry)->delete();
        }, 3);

        return redirect()->route('reports.closed-announcements', [...$filters, 'tab' => 'titular'], 303);
    }

    private function holderRecordForUpdate(Request $request, int $entry): \Illuminate\Database\Query\Builder
    {
        if ($request->user()->hasAnyRole(['Super Admin', 'Admin Nacional'])) {
            $history = $this->nationalHolderHistory();
        } else {
            $institution = $this->localInstitution($request);
            abort_unless($institution, 403);
            $institution->newQuery()->lockForUpdate()->findOrFail($institution->id);
            $history = $this->holderHistory($institution);
        }

        $record = $history->reorder()->where('id', $entry);
        abort_unless((clone $record)->lockForUpdate()->first(['id']), 404);

        return $record;
    }

    private function applications(Request $request)
    {
        $user = $request->user();
        $query = Application::query();
        if ($user->isSuperAdmin()) return $query;
        if ($user->hasRole('Admin Nacional')) {
            return $query->whereHas('nationalReview', fn ($review) => $review->where('administrator_id', $user->id));
        }
        return $query->whereHas('user', fn ($teacher) => $teacher->where('institution_id', $user->institution_id ?: 0));
    }

    private function announcements(Request $request)
    {
        return Announcement::cerrada()->when(!$request->user()->isSuperAdmin(), fn ($query) => $query->whereIn('id',
            $this->applications($request)->select('applications.announcement_id')));
    }

    public function download(Request $request, int $announcement, string $stage)
    {
        abort_unless(in_array($stage, ['local', 'national'], true), 404);
        $user = $request->user();
        if (!$user->isSuperAdmin()) {
            abort_unless($user->hasRole('Admin Nacional') ? $stage === 'national' : $stage === 'local', 403);
        }
        $selected = $this->announcements($request)->findOrFail($announcement);
        $reportApplications = $this->applications($request)->where('announcement_id', $selected->id);
        $institution = $stage === 'local' ? $this->localInstitution($request) : null;
        if ($stage === 'local' && $user->isSuperAdmin() && $request->filled('institution_id')) {
            $filters = $request->validate(['institution_id' => ['required', 'integer', 'min:1']]);
            $institution = Institution::findOrFail($filters['institution_id']);
            $reportApplications->whereHas('user', fn ($teacher) => $teacher->where('institution_id', $institution->id));
        }
        $applications = (clone $reportApplications)->approved()
            ->when($stage === 'national', fn ($query) => $query->finallyApproved())
            ->with(['user.institution', $stage === 'local' ? 'evaluations.evaluator' : 'nationalReview.evaluations.evaluator'])
            ->join('users as report_teachers', 'report_teachers.id', '=', 'applications.user_id')
            ->select('applications.*')->orderBy('report_teachers.name')->orderBy('applications.id')->get();
        $scope = $user->isSuperAdmin() ? 'Todas las instituciones' : ($user->hasRole('Admin Nacional')
            ? 'Solicitudes nacionales asignadas a '.$user->name : ($user->institution?->name ?? 'Sin institucion asignada'));
        $holder = $stage === 'national'
            ? $this->nationalHolderHistory()->value('name')
            : ($institution ? $this->holderHistory($institution)->value('name') : null);
        $evaluators = $stage === 'local' ? Evaluation::query()
            ->whereIn('application_id', $reportApplications->select('applications.id'))
            ->whereIn('evaluations.status', ['approved', 'rejected'])
            ->join('users as report_evaluators', 'report_evaluators.id', '=', 'evaluations.evaluator_id')
            ->distinct()
            ->orderBy('report_evaluators.name')
            ->orderBy('report_evaluators.id')
            ->get(['report_evaluators.id', 'report_evaluators.name'])
            ->pluck('name') : null;
        $pdf = (new \App\Services\ApprovedReportPdf($selected, $stage, $scope, $holder))->render($applications, $evaluators);
        $filename = 'reporte_etapa_'.$stage.'_convocatoria_'.$selected->id.'.pdf';
        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store']);
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'announcement_id' => ['nullable', 'integer', 'min:1'],
            'local_page' => ['nullable', 'integer', 'min:1'],
            'national_page' => ['nullable', 'integer', 'min:1'],
            'holder_search' => ['nullable', 'string', 'max:150'],
            'holder_rows' => ['nullable', 'integer', Rule::in(self::HOLDER_PAGE_SIZES)],
        ]);
        $announcements = $this->announcements($request)
            ->latest('id')->get(['id', 'name']);
        $selectedId = isset($filters['announcement_id']) ? (int) $filters['announcement_id'] : $announcements->first()?->id;
        if ($selectedId) abort_unless($announcements->contains('id', $selectedId), 404);
        $base = $this->applications($request)->where('announcement_id', $selectedId ?: 0)->approved();
        $localInstitution = $this->localInstitution($request);
        $user = $request->user();
        $superAdmin = $user->isSuperAdmin();
        $national = $superAdmin || $user->hasRole('Admin Nacional');
        $holderTab = $request->query('tab') === 'titular';
        $localReportInstitutions = $superAdmin && $selectedId && !$holderTab
            ? Institution::whereIn('id', User::whereIn('id', Application::where('announcement_id', $selectedId)
                ->select('user_id'))->select('institution_id'))->orderBy('name')->orderBy('id')->get(['id', 'name'])
            : [];
        $history = $national && $holderTab ? $this->nationalHolderHistory() : ($localInstitution ? $this->holderHistory($localInstitution) : null);
        $currentHolder = $history ? (clone $history)->first(['id', 'name']) : null;
        $holderSearch = $filters['holder_search'] ?? '';
        $list = function ($query, string $page) {
            return $query->with('user.institution')->join('users as report_teachers', 'report_teachers.id', '=', 'applications.user_id')
                ->select('applications.*')->orderBy('report_teachers.name')->orderBy('applications.id')
                ->paginate(15, ['applications.*'], $page)->withQueryString()->through(fn ($application) => [
                    'id' => $application->id, 'name' => $application->user?->name,
                    'email' => $application->user?->email, 'institution' => $application->user?->institution?->name,
                ]);
        };
        return Inertia::render('Reports/ClosedAnnouncements', [
            'announcements' => $announcements, 'selectedAnnouncementId' => $selectedId,
            'canViewAcademicOfficeHolders' => $localInstitution !== null || $national,
            'canManageAcademicOfficeHolders' => $history !== null,
            'canChangeAcademicOfficeHolder' => $history !== null,
            'nationalHolderOnly' => $national,
            'localReportInstitutions' => $localReportInstitutions,
            ...($history ? [
                'academicOfficeHolder' => $currentHolder?->name,
                'academicOfficeHolderId' => $currentHolder?->id,
                'holderSearch' => $holderSearch,
                'academicOfficeHolderHistory' => $history
                    ->when($holderSearch !== '', fn ($query) => $query->whereRaw(
                        "LOWER(name) LIKE LOWER(?) ESCAPE '!'",
                        ['%'.strtr($holderSearch, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']
                    ))
                    ->paginate((int) ($filters['holder_rows'] ?? 10), ['id', 'name', 'created_at'], 'holder_page')
                    ->appends($request->only('announcement_id', 'holder_search', 'holder_rows'))
                    ->appends('tab', 'titular')
                    ->through(fn ($entry) => [
                        'id' => $entry->id,
                        'name' => $entry->name,
                        'date' => \Illuminate\Support\Carbon::parse($entry->created_at)->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                    ]),
            ] : []),
            ...($request->user()->isSuperAdmin() || !$request->user()->hasRole('Admin Nacional')
                ? ['localApproved' => $list(clone $base, 'local_page')] : []),
            ...($request->user()->isSuperAdmin() || $request->user()->hasRole('Admin Nacional')
                ? ['nationalApproved' => $list((clone $base)->finallyApproved(), 'national_page')] : []),
        ]);
    }
}
