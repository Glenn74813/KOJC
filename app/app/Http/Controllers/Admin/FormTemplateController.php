<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\FormTemplateField;
use App\Models\RegistrationFormField;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Configuration -> Registration forms: reusable forms an event can copy. */
class FormTemplateController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);

        return Inertia::render('config/form-templates/index', [
            'templates' => FormTemplate::withCount('fields')->orderBy('name')->get(['id', 'name', 'max_group_size', 'requires_approval'])
                ->map(fn ($t) => $t->toArray() + ['events' => Event::where('form_template_id', $t->id)->count()]),
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $template = FormTemplate::create($data + ['consent_text' => config('ems.registration.default_consent_text')]);
        $this->audit->log('form_template.created', $template, [], $data);

        return to_route('config.form-templates.show', $template)->with('success', 'Form template created. Add its questions below.');
    }

    public function show(Request $request, FormTemplate $template)
    {
        $this->guard($request);

        return Inertia::render('config/form-templates/show', [
            'template' => $template->load('fields'),
            'fieldTypes' => RegistrationFormField::TYPES,
            'events' => Event::where('form_template_id', $template->id)->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, FormTemplate $template)
    {
        $this->guard($request);
        $this->audit->update($template, $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'requires_approval' => ['boolean'],
            'waitlist_enabled' => ['boolean'],
            'email_required' => ['boolean'],
            'selfie_required' => ['boolean'],
            'max_group_size' => ['required', 'integer', 'min:1', 'max:200'],
            'consent_text' => ['required', 'string', 'max:5000'],
            'consent_version' => ['required', 'string', 'max:20'],
        ]), 'form_template.updated');

        return back()->with('success', 'Form template saved. Events copy it when you choose it on their Registration form tab.');
    }

    public function destroy(Request $request, FormTemplate $template)
    {
        $this->guard($request);
        $this->audit->log('form_template.deleted', $template, ['name' => $template->name]);
        $template->delete();

        return to_route('config.form-templates.index')->with('success', 'Form template deleted. Events keep their own copies.');
    }

    public function storeField(Request $request, FormTemplate $template)
    {
        $this->guard($request);
        $template->fields()->create($this->fieldData($request, $template) + ['sort_order' => (int) $template->fields()->max('sort_order') + 1]);

        return back()->with('success', 'Question added.');
    }

    public function updateField(Request $request, FormTemplate $template, FormTemplateField $field)
    {
        $this->guard($request);
        abort_unless($field->form_template_id === $template->id, 404);
        $field->update($this->fieldData($request, $template, $field));

        return back()->with('success', 'Question saved.');
    }

    public function destroyField(Request $request, FormTemplate $template, FormTemplateField $field)
    {
        $this->guard($request);
        abort_unless($field->form_template_id === $template->id, 404);
        $field->delete();

        return back()->with('success', 'Question removed.');
    }

    private function fieldData(Request $request, FormTemplate $template, ?FormTemplateField $field = null): array
    {
        return $request->validate([
            'key' => ['required', 'regex:/^[a-z][a-z0-9_]{0,59}$/', Rule::notIn(['first_name', 'last_name', 'phone', 'email', 'consent']),
                Rule::unique('form_template_fields')->where('form_template_id', $template->id)->ignore($field?->id)],
            'label' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(RegistrationFormField::TYPES)],
            'options' => ['nullable', 'array', 'required_if:type,select'],
            'options.*' => ['string', 'max:100'],
            'is_required' => ['boolean'],
            'is_sensitive' => ['boolean'],
            'applies_to' => ['required', Rule::in(['leader', 'each_attendee'])],
        ], ['key.regex' => 'Use lowercase letters, numbers and _ (start with a letter).']);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('events.manage'), 403);
    }
}
