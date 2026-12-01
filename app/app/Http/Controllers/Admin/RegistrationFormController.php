<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\FormTemplateApplier;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormField;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Registration form builder: settings + custom fields per event. */
class RegistrationFormController extends Controller
{
    public function edit(Event $event)
    {
        $this->authorize('update', $event);
        $form = $event->forms()->with('fields')->first() ?? $event->forms()->create([
            'name' => 'Registration',
            'consent_text' => config('ems.registration.default_consent_text'),
            'max_group_size' => 1,
        ])->fresh('fields'); // fresh(): include database defaults (status, consent_version, ...)

        return Inertia::render('events/form', [
            'event' => $event->only(['id', 'name', 'slug', 'status']),
            'form' => $form,
            'zones' => $event->seatGroups()->where('status', 'active')->orderBy('sort_order')->get(['id', 'code', 'name', 'capacity', 'allocated_count', 'numbered']),
            'defaultZone' => $event->registrationSeatGroup()?->only(['id', 'name']),
            'fieldTypes' => RegistrationFormField::TYPES,
            'publicUrl' => route('public.register', $event->slug),
            'templates' => FormTemplate::orderBy('name')->get(['id', 'name']),
            'currentTemplate' => $event->formTemplate?->only(['id', 'name']),
            'hasRegistrations' => $event->registrations()->exists(),
        ]);
    }

    /** Copy a form template (settings, privacy notice, questions) into this event's form. */
    public function applyTemplate(Request $request, Event $event, FormTemplateApplier $applier)
    {
        $this->authorize('update', $event);
        $template = FormTemplate::findOrFail($request->validate(['form_template_id' => ['required', 'string']])['form_template_id']);
        $applier->apply($event, $template);

        return back()->with('success', "Form template \"{$template->name}\" copied into this event. Edit it here without changing the template.");
    }

    public function update(Request $request, Event $event, RegistrationForm $form, AuditLogger $audit)
    {
        $this->authorize('update', $event);
        abort_unless($form->event_id === $event->id, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in(['active', 'closed'])],
            'seat_group_id' => ['nullable', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)->where('status', 'active')],
            'requires_approval' => ['boolean'],
            'waitlist_enabled' => ['boolean'],
            'email_required' => ['boolean'],
            'max_group_size' => ['required', 'integer', 'min:1', 'max:200'],
            'consent_text' => ['required', 'string', 'max:5000'],
            'consent_version' => ['required', 'string', 'max:20'],
        ]);
        $audit->update($form, $data, 'registration_form.updated');

        return back()->with('success', 'Form saved.');
    }

    public function storeField(Request $request, Event $event, RegistrationForm $form)
    {
        $this->authorize('update', $event);
        abort_unless($form->event_id === $event->id, 404);
        $form->fields()->create($this->fieldData($request, $form) + ['sort_order' => (int) $form->fields()->max('sort_order') + 1]);

        return back()->with('success', 'Field added.');
    }

    public function updateField(Request $request, Event $event, RegistrationForm $form, RegistrationFormField $field)
    {
        $this->authorize('update', $event);
        abort_unless($form->event_id === $event->id && $field->form_id === $form->id, 404);
        $field->update($this->fieldData($request, $form, $field));

        return back()->with('success', 'Field saved.');
    }

    public function destroyField(Event $event, RegistrationForm $form, RegistrationFormField $field)
    {
        $this->authorize('update', $event);
        abort_unless($form->event_id === $event->id && $field->form_id === $form->id, 404);
        $field->delete();

        return back()->with('success', 'Field removed.');
    }

    private function fieldData(Request $request, RegistrationForm $form, ?RegistrationFormField $field = null): array
    {
        $data = $request->validate([
            'key' => ['required', 'regex:/^[a-z][a-z0-9_]{0,59}$/', Rule::notIn(['first_name', 'last_name', 'phone', 'email', 'consent']),
                Rule::unique('registration_form_fields')->where('form_id', $form->id)->ignore($field?->id)],
            'label' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(RegistrationFormField::TYPES)],
            'options' => ['nullable', 'array', 'required_if:type,select'],
            'options.*' => ['string', 'max:100'],
            'is_required' => ['boolean'],
            'is_sensitive' => ['boolean'],
            'applies_to' => ['required', Rule::in(['leader', 'each_attendee'])],
        ]);

        return $data;
    }
}
