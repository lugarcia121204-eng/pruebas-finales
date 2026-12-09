<?php

namespace Tests\Feature;

use App\Models\{Announcement, Application, Institution, NationalReview, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClosedAnnouncementReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake('public');

    }


    public function test_reports_separate_both_approvals_and_enforce_role_and_institution_access(): void
    {
        foreach (['Super Admin', 'Admin', 'Admin Nacional', 'Docente'] as $role) Role::findOrCreate($role, 'web');
        $super = User::factory()->create(); $super->assignRole('Super Admin');
        $national = User::factory()->create(); $national->assignRole('Admin Nacional');
        $otherNational = User::factory()->create(); $otherNational->assignRole('Admin Nacional');
        $state = DB::table('states')->insertGetId(['name' => 'Prueba', 'abbreviation' => 'PR']);
        $a = Institution::create(['name' => 'Sede A', 'state_id' => $state]);
        $b = Institution::create(['name' => 'Sede B', 'state_id' => $state]);
        $admin = User::factory()->create(['institution_id' => $a->id]); $admin->assignRole('Admin');
        $closed = Announcement::create(['name' => 'Cerrada', 'status' => 'cerrada']);
        $open = Announcement::create(['name' => 'Abierta', 'status' => 'activa']);
        $applications = [];
        foreach ([[$a, 'approved', 'approved', $national], [$a, 'approved', 'rejected', $national], [$b, 'approved', 'approved', $otherNational], [$a, 'pending', 'pending', $national], [$a, 'rejected', 'pending', $national]] as [$institution, $localStatus, $nationalStatus, $assigned]) {
            $teacher = User::factory()->create(['institution_id' => $institution->id]);
            $application = Application::create(['user_id' => $teacher->id, 'announcement_id' => $closed->id, 'status' => $localStatus]);
            NationalReview::create(['application_id' => $application->id, 'administrator_id' => $assigned->id, 'assigned_by' => $super->id, 'status' => $nationalStatus]);
            $applications[] = $application;
        }
        Application::create(['user_id' => $admin->id, 'announcement_id' => $open->id, 'status' => 'approved']);
        $url = route('reports.closed-announcements');
        $localPdf = route('reports.closed-announcements.pdf', ['announcement' => $closed->id, 'stage' => 'local']);
        $nationalPdf = route('reports.closed-announcements.pdf', ['announcement' => $closed->id, 'stage' => 'national']);
        foreach ([$localPdf, $nationalPdf] as $pdfUrl) {
            $response = $this->actingAs($super)->get($pdfUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        }
        $localEvaluator = User::factory()->create(['name' => 'Evaluador Local de Prueba']);
        $otherEvaluator = User::factory()->create(['name' => 'Evaluador Externo de Prueba']);
        \App\Models\Evaluation::create(['application_id' => $applications[4]->id, 'evaluator_id' => $localEvaluator->id, 'status' => 'rejected']);
        \App\Models\Evaluation::create(['application_id' => $applications[2]->id, 'evaluator_id' => $otherEvaluator->id, 'status' => 'approved']);
        $localContent = $this->actingAs($admin)->get($localPdf)->assertOk()->getContent();
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $localContent, $streams);
        $localText = implode("\n", array_map(fn ($stream) => @gzuncompress($stream) ?: '', $streams[1]));
        $this->assertStringContainsString('(Evaluador Local de Prueba) Tj', $localText);
        $this->assertStringNotContainsString('(Evaluador Externo de Prueba) Tj', $localText);
        $this->get($nationalPdf)->assertForbidden();
        $this->actingAs($national)->get($nationalPdf)->assertOk();
        $this->get($localPdf)->assertForbidden();
        $this->actingAs($super)->get(route('reports.closed-announcements.pdf', ['announcement' => $open->id, 'stage' => 'local']))->assertNotFound();

        $this->actingAs($super)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('announcements', 1)->where('selectedAnnouncementId', $closed->id)->where('localApproved.total', 3)->where('nationalApproved.total', 2));
        $this->get($url.'?announcement_id='.$open->id)->assertNotFound();
        $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('localApproved.total', 2)->missing('nationalApproved'));
        $this->get($url.'?national_page=1')->assertOk()->assertInertia(fn (Assert $page) => $page->missing('nationalApproved'));
        $this->actingAs($national)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->missing('localApproved')->where('nationalApproved.total', 1));
        $this->get($url.'?local_page=1')->assertOk()->assertInertia(fn (Assert $page) => $page->missing('localApproved'));
        foreach ([$a->id => 'Titular A', $b->id => 'Titular B'] as $institutionId => $name) {
            DB::table('academic_office_holder_changes')->insert(['institution_id' => $institutionId, 'name' => $name, 'created_at' => now()]);
        }
        $nationalHolderUrl = $url.'?tab=titular';
        $this->get($nationalHolderUrl)->assertInertia(fn (Assert $page) => $page
            ->missing('holderInstitutions')->where('academicOfficeHolder', null)
            ->where('canChangeAcademicOfficeHolder', true)->where('canManageAcademicOfficeHolders', true));
        $holderUpdate = route('reports.closed-announcements.academic-office-holder.update');
        $this->patch($holderUpdate, ['name' => 'Titular ajeno', 'holder_institution_id' => $b->id])->assertSessionHasErrors('holder_institution_id');
        $this->from($nationalHolderUrl)->patch($holderUpdate, ['name' => 'Titular nacional inicial'])
            ->assertStatus(303)->assertRedirect($nationalHolderUrl);
        $this->actingAs($admin)->get($nationalHolderUrl)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Titular A')->has('academicOfficeHolderHistory.data', 1)
            ->where('canManageAcademicOfficeHolders', true));
        $this->actingAs($super)->get($nationalHolderUrl)->assertInertia(fn (Assert $page) => $page
            ->missing('holderInstitutions')->where('academicOfficeHolder', 'Titular nacional inicial')
            ->where('canChangeAcademicOfficeHolder', true)->where('canManageAcademicOfficeHolders', true));
        $this->patch($holderUpdate, ['name' => 'Titular no permitido', 'holder_institution_id' => $b->id])
            ->assertSessionHasErrors('holder_institution_id');
        $this->from($nationalHolderUrl)->patch($holderUpdate, ['name' => 'Nuevo titular nacional'])
            ->assertStatus(303)->assertRedirect($nationalHolderUrl);
        $this->get($nationalHolderUrl)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Nuevo titular nacional')->has('academicOfficeHolderHistory.data', 2));
        $this->assertDatabaseHas('academic_office_holder_changes', ['institution_id' => $b->id, 'name' => 'Titular B']);
        $this->assertDatabaseCount('academic_office_holder_changes', 2);
        $nationalContent = $this->get($nationalPdf)->assertOk()->getContent();
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $nationalContent, $nationalStreams);
        $nationalText = implode("\n", array_map(fn ($stream) => @gzuncompress($stream) ?: '', $nationalStreams[1]));
        $this->assertSame(2, substr_count($nationalText, 'Nuevo titular nacional) Tj'));
        $nationalEntry = DB::table('national_academic_office_holder_changes')->where('name', 'Nuevo titular nacional')->first();
        $nationalEdit = route('reports.closed-announcements.academic-office-holder.edit', $nationalEntry->id);
        $nationalDelete = route('reports.closed-announcements.academic-office-holder.destroy', $nationalEntry->id);
        $this->actingAs($national)->from($nationalHolderUrl)->patch($nationalEdit, ['name' => 'Titular nacional corregido'])
            ->assertStatus(303);
        $this->assertDatabaseHas('national_academic_office_holder_changes', [
            'id' => $nationalEntry->id, 'name' => 'Titular nacional corregido', 'created_at' => $nationalEntry->created_at,
        ]);
        $this->actingAs($super)->delete($nationalDelete)->assertStatus(303)->assertRedirect($nationalHolderUrl);
        $this->get($nationalHolderUrl)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Titular nacional inicial')->has('academicOfficeHolderHistory.data', 1));
        $this->assertDatabaseHas('academic_office_holder_changes', ['institution_id' => $b->id, 'name' => 'Titular B']);
        $this->actingAs($admin)->from($url.'?tab=titular')->patch($holderUpdate, ['name' => 'Titular actualizado por sede'])
            ->assertStatus(303);
        $this->actingAs($super)->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('localReportInstitutions', 2)->where('localReportInstitutions.0.id', $a->id));
        $institutionPdf = $this->get($localPdf.'?institution_id='.$a->id)->assertOk()->getContent();
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $institutionPdf, $institutionStreams);
        $institutionText = implode("\n", array_map(fn ($stream) => @gzuncompress($stream) ?: '', $institutionStreams[1]));
        $this->assertSame(2, substr_count($institutionText, 'Titular actualizado por sede) Tj'));
        $this->assertStringContainsString('(Evaluador Local de Prueba) Tj', $institutionText);
        $this->assertStringNotContainsString('(Evaluador Externo de Prueba) Tj', $institutionText);
        $this->actingAs($otherNational)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->missing('localApproved')->where('nationalApproved.total', 1));
        $admin->update(['institution_id' => null]);
        $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('announcements', 0)->where('localApproved.total', 0)->missing('nationalApproved'));
        $this->get($url.'?announcement_id='.$closed->id)->assertNotFound();
        $this->get($localPdf)->assertNotFound();
        $teacher = User::factory()->create(); $teacher->assignRole('Docente');
        $this->actingAs($teacher)->get($url)->assertForbidden();
        $this->get($localPdf)->assertForbidden();
        $this->get($nationalPdf)->assertForbidden();
    }

    public function test_report_appears_when_announcement_is_closed_and_keeps_older_closed_announcements(): void
    {
        Role::findOrCreate('Super Admin', 'web');
        $super = User::factory()->create(); $super->assignRole('Super Admin');
        $announcement = Announcement::create(['name' => 'Prueba', 'status' => 'activa']);
        $teacher = User::factory()->create();
        Application::create(['user_id' => $teacher->id, 'announcement_id' => $announcement->id, 'status' => 'approved']);
        $url = route('reports.closed-announcements');
        $this->actingAs($super)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('announcements', 0));
        $announcement->update(['status' => 'cerrada']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('announcements', 1)->where('localApproved.total', 1)->where('nationalApproved.total', 0));
        Announcement::create(['name' => 'Otra cerrada', 'status' => 'cerrada']);
        $this->get($url.'?announcement_id='.$announcement->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('announcements', 2)->where('localApproved.total', 1));
    }

    public function test_local_academic_office_holder_history_is_scoped_to_the_institution(): void
    {
        foreach (['Admin', 'Admin Nacional'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $state = DB::table('states')->insertGetId(['name' => 'Prueba', 'abbreviation' => 'PR']);
        $first = Institution::create(['name' => 'Sede A', 'state_id' => $state]);
        $second = Institution::create(['name' => 'Sede B', 'state_id' => $state]);
        $admin = User::factory()->create(['institution_id' => $first->id])->assignRole('Admin');
        $other = User::factory()->create(['institution_id' => $second->id])->assignRole('Admin');
        $national = User::factory()->create(['institution_id' => $first->id])->assignRole('Admin Nacional');
        $unassigned = User::factory()->create()->assignRole('Admin');
        $index = route('reports.closed-announcements', ['tab' => 'titular']);
        $update = route('reports.closed-announcements.academic-office-holder.update');

        $this->actingAs($admin)->from($index)->patch($update, ['name' => '   '])->assertSessionHasErrors('name');
        foreach (['Primer Titular', 'Nuevo Titular', 'Nuevo Titular'] as $name) {
            $this->from($index)->patch($update, ['name' => $name, 'institution_id' => $second->id])
                ->assertStatus(303)->assertRedirect($index);
        }

        $this->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Nuevo Titular')
            ->has('academicOfficeHolderHistory.data', 2)
            ->where('academicOfficeHolderHistory.data.0.name', 'Nuevo Titular')
            ->where('academicOfficeHolderHistory.data.1.name', 'Primer Titular'));
        $this->get($index.'&holder_search=primer&holder_rows=5')->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Nuevo Titular')
            ->where('academicOfficeHolderHistory.per_page', 5)
            ->has('academicOfficeHolderHistory.data', 1)
            ->where('academicOfficeHolderHistory.data.0.name', 'Primer Titular'));
        $this->get($index.'&holder_search=%25')->assertInertia(fn (Assert $page) => $page
            ->has('academicOfficeHolderHistory.data', 0));

        $currentId = DB::table('academic_office_holder_changes')->where('name', 'Nuevo Titular')->value('id');
        $edit = route('reports.closed-announcements.academic-office-holder.edit', $currentId);
        $delete = route('reports.closed-announcements.academic-office-holder.destroy', $currentId);
        $this->actingAs($other)->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', null)->has('academicOfficeHolderHistory.data', 0));
        $this->delete($delete)->assertNotFound();
        $this->patch($edit, ['name' => 'Nombre ajeno'])->assertNotFound();
        $this->actingAs($national)->get($index)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('nationalApproved')
            ->where('canViewAcademicOfficeHolders', true)
            ->missing('holderInstitutions')
            ->where('academicOfficeHolder', null)
            ->has('academicOfficeHolderHistory.data', 0));
        $this->patch($update, ['name' => 'Otro Titular', 'holder_institution_id' => $first->id])->assertSessionHasErrors('holder_institution_id');
        $this->delete($delete)->assertNotFound();
        $this->actingAs($unassigned)->patch($update, ['name' => 'Otro Titular'])->assertForbidden();
        $this->assertDatabaseCount('academic_office_holder_changes', 2);

        $registeredAt = DB::table('academic_office_holder_changes')->where('id', $currentId)->value('created_at');
        $this->actingAs($admin)->from($index)->patch($edit, ['name' => ''])->assertSessionHasErrorsIn('holderEdit', 'name');
        $this->from($index)->patch($edit, ['name' => 'Titular corregido'])->assertRedirect($index);
        $this->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Titular corregido')
            ->has('academicOfficeHolderHistory.data', 2));
        $this->assertDatabaseHas('academic_office_holder_changes', ['id' => $currentId, 'name' => 'Titular corregido', 'created_at' => $registeredAt]);

        $closed = Announcement::create(['name' => 'Cerrada', 'status' => 'cerrada']);
        Application::create(['user_id' => $admin->id, 'announcement_id' => $closed->id, 'status' => 'approved']);
        $download = route('reports.closed-announcements.pdf', ['announcement' => $closed->id, 'stage' => 'local']);
        $content = $this->actingAs($admin)->get($download)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/%PDF-/', $content);

        $this->delete($delete, ['holder_search' => 'primer'])->assertStatus(303)
            ->assertRedirect(route('reports.closed-announcements', ['holder_search' => 'primer', 'tab' => 'titular']));
        $this->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('academicOfficeHolder', 'Primer Titular')
            ->has('academicOfficeHolderHistory.data', 1));
        $this->assertDatabaseMissing('academic_office_holder_changes', ['id' => $currentId]);
    }

    public function test_local_pdf_writes_the_configured_holder_in_both_locations(): void
    {
        $pdf = new \App\Services\ApprovedReportPdf(new Announcement(), 'local', 'Prueba', 'Nuevo Titular');
        $pdf->SetCompression(false);

        $this->assertSame(2, substr_count($pdf->render(collect()), 'Nuevo Titular) Tj'));
    }

    public function test_local_signatures_list_each_evaluator_who_finished_once(): void
    {
        $applications = collect([
            [1, 'Eva Final', 'approved'],
            [1, 'Eva Final', 'rejected'],
            [2, 'Elena Final', 'rejected'],
            [3, 'Eva Pendiente', 'pending'],
        ])->map(function (array $entry) {
            [$id, $name, $status] = $entry;
            $evaluation = new \App\Models\Evaluation(['evaluator_id' => $id, 'status' => $status]);
            $evaluation->setRelation('evaluator', new User(['name' => $name]));

            return (new Application())->setRelation('user', null)->setRelation('evaluations', collect([$evaluation]));
        });
        $pdf = new \App\Services\ApprovedReportPdf(new Announcement(), 'local', 'Prueba');
        $pdf->SetCompression(false);
        $content = $pdf->render($applications);
        $signatures = explode('(Firmas de las Personas Evaluadoras) Tj', $content, 2)[1];

        $this->assertSame(1, substr_count($signatures, '(Eva Final) Tj'));
        $this->assertSame(1, substr_count($signatures, '(Elena Final) Tj'));
        $this->assertStringNotContainsString('(Eva Pendiente) Tj', $signatures);
    }

    public function test_acta_date_and_time_follow_each_export_in_mexico_city(): void
    {
        $announcement = new Announcement(['name' => 'Prueba']);
        try {
            foreach (['local', 'national'] as $stage) {
                foreach ([
                    ['2026-11-23 05:45:00 UTC', '23:45', '22 de noviembre de 2026'],
                    ['2026-11-24 16:07:00 UTC', '10:07', '24 de noviembre de 2026'],
                ] as [$instant, $time, $date]) {
                    $this->travelTo(\Carbon\Carbon::parse($instant));
                    $pdf = new \App\Services\ApprovedReportPdf($announcement, $stage, 'Prueba');
                    $pdf->SetCompression(false);
                    $content = $pdf->render(collect());
                    $this->assertStringContainsString($time.' horas del', $content);
                    $this->assertStringContainsString($date, $content);
                    $this->assertStringNotContainsString('13:48 horas', $content);
                }
            }
        } finally {
            $this->travelBack();
        }
    }

    public function test_acta_uses_stage_evaluations_without_fabricating_participant_points_or_levels(): void
    {
        $announcement = new Announcement(['name' => 'Prueba']);
        $teacher = new User(['name' => 'Participante actual', 'email' => 'docente@example.test']);
        $teacher->setRelation('institution', new Institution(['name' => 'Instituto actual']));
        $evaluator = new User(['name' => 'Evaluador actual']);
        $local = new \App\Models\Evaluation(['evaluator_id' => 5, 'status' => 'approved', 'score' => 37]);
        $local->setRelation('evaluator', $evaluator);
        $national = new \App\Models\NationalEvaluation(['evaluator_id' => 5, 'status' => 'completed', 'score' => 19]);
        $national->setRelation('evaluator', $evaluator);
        $review = new NationalReview();
        $review->setRelation('evaluations', collect([$national]));
        $application = new Application();
        $application->setRelation('user', $teacher)->setRelation('evaluations', collect([$local]))->setRelation('nationalReview', $review);
        foreach (['local' => '37', 'national' => '19'] as $stage => $score) {
            $pdf = new \App\Services\ApprovedReportPdf($announcement, $stage, 'Todas las instituciones');
            $pdf->SetCompression(false);
            $content = $pdf->render(collect([$application]));
            $this->assertStringContainsString('Participante actual', $content);
            $this->assertStringContainsString('Evaluador actual', $content);
            $this->assertStringContainsString('Instituto actual', $content);
            $this->assertStringContainsString('('.$score.') Tj', $content);
            $this->assertStringNotContainsString('('.($stage === 'local' ? '19' : '37').') Tj', $content);
            $this->assertStringContainsString('/Subtype /Form', $content);
        }
        $pdf = new \App\Services\ApprovedReportPdf($announcement, 'local', 'Todas las instituciones');
        $pdf->SetCompression(false);
        $content = $pdf->render(collect(array_fill(0, 100, $application)));
        $this->assertGreaterThan(2, $pdf->PageNo());
        $this->assertSame(100, substr_count($content, '(Participante actual) Tj'));
        $this->assertSame(100, substr_count($content, '(37) Tj'));
    }
}
