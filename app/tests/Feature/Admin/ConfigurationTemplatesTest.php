<?php

use App\Models\FormTemplate;
use App\Models\RegistrationFormField;
use Tests\Support\Scenario;

it('copies a form template into an event, replacing its questions', function () {
    $s = Scenario::make();
    RegistrationFormField::create(['form_id' => $s->form->id, 'key' => 'old', 'label' => 'Old', 'type' => 'text']);
    $template = FormTemplate::create(['name' => 'New', 'consent_text' => 'New notice', 'requires_approval' => true]);
    $template->fields()->create(['key' => 'shirt', 'label' => 'Shirt size', 'type' => 'select', 'options' => ['S', 'M']]);

    $this->actingAs(Scenario::admin())->post("/events/{$s->event->id}/form/template", ['form_template_id' => $template->id])->assertSessionHas('success');
    $form = $s->form->fresh('fields');
    expect($form->fields->pluck('key')->all())->toBe(['shirt'])
        ->and($form->consent_text)->toBe('New notice')
        ->and($form->requires_approval)->toBeTrue()
        ->and($s->event->fresh()->form_template_id)->toBe($template->id);
});
