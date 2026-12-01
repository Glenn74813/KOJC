<?php

use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\RegistrationFormField;
use App\Models\SeatGroup;
use App\Models\SeatingPlan;
use App\Models\TicketType;
use App\Models\Venue;
use App\Models\VenueGate;
use Tests\Support\Scenario;

function venueWithGates(): Venue
{
    $venue = Venue::factory()->create(['approved_capacity' => 1000]);
    $ga = $venue->zones()->create(['code' => 'GA', 'name' => 'General Admission', 'capacity' => 900]);
    $vip = $venue->zones()->create(['code' => 'VIP', 'name' => 'VIP', 'capacity' => 100]);
    VenueGate::create(['venue_id' => $venue->id, 'venue_zone_id' => $ga->id, 'gate_code' => 'G1', 'name' => 'Gate 1', 'sort_order' => 1]);
    VenueGate::create(['venue_id' => $venue->id, 'venue_zone_id' => $ga->id, 'gate_code' => 'G2', 'name' => 'Gate 2', 'sort_order' => 2]);
    VenueGate::create(['venue_id' => $venue->id, 'venue_zone_id' => $vip->id, 'gate_code' => 'V1', 'name' => 'VIP gate', 'sort_order' => 3]);

    return $venue;
}

it('builds a seating plan from zones, with zone caps and same-zone gates', function () {
    $admin = Scenario::admin();
    $venue = venueWithGates();
    $this->actingAs($admin)->post('/config/seating-plans', ['venue_id' => $venue->id, 'name' => 'Standard', 'from_zones' => true])->assertRedirect();
    $plan = SeatingPlan::firstOrFail();
    $groups = $plan->groups()->with('gates.gate')->get()->keyBy('code');

    expect($groups)->toHaveCount(2)
        ->and($groups['GA']->capacity)->toBe(900)
        ->and($groups['GA']->gates->pluck('gate.gate_code')->sort()->values()->all())->toBe(['G1', 'G2'])
        ->and($groups['GA']->gates->where('is_primary', true))->toHaveCount(1);

    // Zone cap: GA is full in this plan.
    $this->actingAs($admin)->post("/config/seating-plans/{$plan->id}/groups", ['code' => 'GA2', 'name' => 'More', 'capacity' => 1, 'venue_zone_id' => $groups['GA']->venue_zone_id])
        ->assertSessionHasErrors('capacity');
    // Same-zone gates only.
    $v1 = VenueGate::where('gate_code', 'V1')->first();
    $this->actingAs($admin)->post("/config/seating-plans/{$plan->id}/groups/{$groups['GA']->id}/gates", ['venue_gate_id' => $v1->id])->assertSessionHasErrors('venue_gate_id');
    // Ticket type needs a seat group of this plan.
    $this->actingAs($admin)->post("/config/seating-plans/{$plan->id}/ticket-types", ['code' => 'REG', 'name' => 'Regular', 'max_per_registration' => 10])->assertSessionHasErrors('default_group_id');
    $this->actingAs($admin)->post("/config/seating-plans/{$plan->id}/ticket-types", ['code' => 'REG', 'name' => 'Regular', 'max_per_registration' => 10, 'default_group_id' => $groups['GA']->id])->assertSessionHasNoErrors();
});

it('creates an event with a seating plan and form template, as independent copies', function () {
    $admin = Scenario::admin();
    $venue = venueWithGates();
    $this->actingAs($admin)->post('/config/seating-plans', ['venue_id' => $venue->id, 'name' => 'Standard', 'from_zones' => true]);
    $plan = SeatingPlan::firstOrFail();
    $ga = $plan->groups()->where('code', 'GA')->first();
    $plan->ticketTypes()->create(['code' => 'REG', 'name' => 'Regular', 'default_group_id' => $ga->id]);
    $template = FormTemplate::create(['name' => 'Std', 'consent_text' => 'I agree.', 'max_group_size' => 4]);
    $template->fields()->create(['key' => 'church', 'label' => 'Church', 'type' => 'text']);

    $this->actingAs($admin)->post('/events', [
        'venue_id' => $venue->id, 'name' => 'Rally', 'slug' => 'rally', 'status' => 'registration_open', 'approved_capacity' => 1000,
        'starts_at' => now()->addDays(5)->toIso8601String(), 'ends_at' => now()->addDays(5)->addHours(3)->toIso8601String(),
        'reentry_policy' => 'none', 'duplicate_window_seconds' => 10, 'device_lease_hours' => 12,
        'seating_plan_id' => $plan->id, 'form_template_id' => $template->id,
    ])->assertSessionHasNoErrors();
    $event = Event::where('slug', 'rally')->firstOrFail();

    $copy = SeatGroup::where('event_id', $event->id)->where('code', 'GA')->firstOrFail();
    expect($event->gates()->count())->toBe(3)
        ->and($copy->capacity)->toBe(900)
        ->and($copy->access()->count())->toBe(2)
        ->and(TicketType::where('event_id', $event->id)->where('code', 'REG')->value('default_seat_group_id'))->toBe($copy->id)
        ->and($event->forms()->first()->max_group_size)->toBe(4)
        ->and($event->forms()->first()->fields()->pluck('key')->all())->toBe(['church'])
        ->and($event->fresh()->registrationProblems())->toBe([]);

    // Editing the event's copy doesn't touch the plan, and vice versa.
    $copy->update(['capacity' => 500]);
    expect($ga->fresh()->capacity)->toBe(900);
});

it('refuses to replace seating once tickets were issued', function () {
    $s = Scenario::make();
    $s->ticket();
    $plan = SeatingPlan::create(['venue_id' => $s->event->venue_id, 'name' => 'Other']);
    $this->actingAs(Scenario::admin())->post("/events/{$s->event->id}/seating-plan", ['seating_plan_id' => $plan->id])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'Tickets were already issued'));
    expect(SeatGroup::where('event_id', $s->event->id)->count())->toBe(3);
});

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

it('adds new venue gates to open events and blocks deleting gates in use', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $closed = Event::factory()->create(['venue_id' => $s->event->venue_id, 'status' => 'closed']);
    $this->actingAs($admin)->post("/config/venues/{$s->event->venue_id}/gates", ['gate_code' => 'N1', 'name' => 'New', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->mainZone->id]);

    expect($s->event->gates()->where('gate_code', 'N1')->exists())->toBeTrue()
        ->and($closed->gates()->where('gate_code', 'N1')->exists())->toBeFalse();

    $this->actingAs($admin)->delete("/config/venues/{$s->event->venue_id}/gates/{$s->g1->venue_gate_id}")->assertSessionHas('error');
    $n1 = VenueGate::where('gate_code', 'N1')->first();
    $this->actingAs($admin)->delete("/config/venues/{$s->event->venue_id}/gates/{$n1->id}")->assertSessionHas('success');
    expect($s->event->gates()->where('gate_code', 'N1')->exists())->toBeFalse();
});
