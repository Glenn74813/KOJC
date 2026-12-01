<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\RegistrationForm;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Copies a registration form template (settings, privacy notice, custom fields) into an
 * event's own form. Answers already given by registrants are kept; only the questions change.
 */
class FormTemplateApplier
{
    public function __construct(private AuditLogger $audit) {}

    public function apply(Event $event, FormTemplate $template): RegistrationForm
    {
        $template = $template->fresh('fields'); // include database defaults of a just-created template

        return DB::transaction(function () use ($event, $template) {
            $form = $event->forms()->first() ?? $event->forms()->create([
                'name' => 'Registration', 'consent_text' => $template->consent_text,
                'ticket_type_id' => $event->ticketTypes()->where('is_walkin', false)->value('id'),
            ]);
            $form->update([
                'name' => $template->name,
                'requires_approval' => $template->requires_approval,
                'waitlist_enabled' => $template->waitlist_enabled,
                'email_required' => $template->email_required,
                'max_group_size' => $template->max_group_size,
                'consent_text' => $template->consent_text,
                'consent_version' => $template->consent_version,
            ]);
            $form->fields()->delete();
            foreach ($template->fields as $f) {
                $form->fields()->create($f->only(['key', 'label', 'type', 'options', 'is_required', 'is_sensitive', 'applies_to', 'sort_order']));
            }
            $event->update(['form_template_id' => $template->id]);
            $this->audit->log('event.form_template_applied', $event, [], ['form_template' => $template->name], null, $event->id);

            return $form;
        });
    }
}
