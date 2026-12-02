<?php

use App\Models\AuditLog;
use App\Models\FormTemplate;
use Tests\Support\Scenario;

it('deletes a form template; events that used it keep their own form', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $template = FormTemplate::create(['name' => 'Old form', 'consent_text' => 'Consent']);
    $template->fields()->create(['key' => 'church', 'label' => 'Church', 'type' => 'text', 'applies_to' => 'leader', 'sort_order' => 1]);
    $s->event->forceFill(['form_template_id' => $template->id])->save();

    $this->actingAs($admin)->delete("/config/forms/{$template->id}")->assertRedirect('/config/forms')->assertSessionHas('success');

    expect(FormTemplate::find($template->id))->toBeNull()
        ->and($s->event->fresh()->form_template_id)->toBeNull()
        ->and(AuditLog::where('action', 'form_template.deleted')->count())->toBe(1);

    $this->actingAs(Scenario::userWithRole('Registration Staff'))->delete('/config/forms/'.FormTemplate::create(['name' => 'X', 'consent_text' => 'Consent'])->id)->assertForbidden();
});
