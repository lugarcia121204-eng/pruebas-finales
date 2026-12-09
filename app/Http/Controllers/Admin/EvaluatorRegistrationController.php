<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;

class EvaluatorRegistrationController extends Controller
{
    public function create(Request $request)
    {
        $national = $request->routeIs('national-review.evaluators.*');
        $institution = $national ? null : $request->user()->institution;
        abort_unless($national || $institution, 403);

        return Inertia::render('SuperAdmin/Security/Users/Create', [
            'title' => 'Agregar Evaluador',
            'routeName' => $national ? 'national-review.evaluators.' : 'admin.evaluators.',
            'roles' => [],
            'evaluatorOnly' => true,
            'fixedInstitution' => $institution?->name,
            'institutions' => $national ? Institution::orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request)
    {
        $national = $request->routeIs('national-review.evaluators.*');
        $institution = $national ? null : $request->user()->institution;
        abort_unless($national || $institution, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:20'],
            'institution_id' => $national
                ? ['required', 'integer', Rule::exists('institutions', 'id')->whereNull('deleted_at')]
                : ['exclude'],
        ], [], [
            'institution_id' => 'institución',
            'name' => 'nombre',
            'email' => 'correo electrónico',
            'password' => 'contraseña',
        ]);
        $data['institution_id'] ??= $institution?->id;

        try {
            DB::transaction(function () use ($request, $data, $national) {
                $evaluator = new User($data);
                if ($national) {
                    $evaluator->evaluator_created_by = $request->user()->id;
                }
                $evaluator->save();
                $evaluator->assignRole(Role::findOrCreate('Evaluador', 'web'));
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (!User::where('email', $data['email'])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => 'Este correo electrónico ya está registrado.']);
        }

        return redirect()->route($national ? 'national-review.evaluators.index' : 'admin.evaluators.index');
    }
}
