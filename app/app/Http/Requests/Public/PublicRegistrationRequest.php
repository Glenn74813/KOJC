<?php

namespace App\Http\Requests\Public;

use App\Models\Event;
use App\Models\RegistrationForm;
use App\Support\PhoneNumber;
use App\Support\Selfie;
use App\Support\Turnstile;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Builds validation rules from the event's form, including custom fields. */
class PublicRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function form(): RegistrationForm
    {
        /** @var Event $event */
        $event = $this->route('event');

        return $event->forms()->where('status', 'active')->with('fields')->firstOrFail();
    }

    public function rules(): array
    {
        $form = $this->form();
        $phone = function (string $attr, mixed $value, Closure $fail) {
            // 'string' fails separately for a list; only text is checked as a number
            if ($value && is_string($value) && ! PhoneNumber::isValid($value)) {
                $fail('Enter a valid Philippine mobile number, e.g. 09171234567.');
            }
        };
        $rules = [
            'website' => ['prohibited'], // honeypot
            // the zone chosen: one that is on and open for online registration (blank = the default zone)
            'seat_group_id' => ['nullable', 'string', Rule::exists('seat_groups', 'id')
                ->where('event_id', $this->route('event')->id)->where('status', 'active')->where('allow_online', true)],
            'consent' => ['accepted'],
            'leader.first_name' => ['required', 'string', 'max:100'],
            'leader.last_name' => ['required', 'string', 'max:100'],
            'leader.phone' => ['required', 'string', 'max:20', $phone],
            'leader.email' => [$form->email_required ? 'required' : 'nullable', 'email', 'max:190'],
            'members' => ['array', 'max:'.max(0, $form->max_group_size - 1)],
            'members.*.first_name' => ['required', 'string', 'max:100'],
            'members.*.last_name' => ['required', 'string', 'max:100'],
            'members.*.phone' => ['nullable', 'string', 'max:20', $phone],
            'members.*.email' => ['nullable', 'email', 'max:190'],
        ];
        foreach ($form->fields as $field) {
            $r = [$field->is_required ? 'required' : 'nullable'];
            $r[] = match ($field->type) {
                'number' => 'numeric',
                'date' => 'date',
                'checkbox' => 'boolean',
                'select' => 'in:'.implode(',', $field->options ?? []),
                default => 'string',
            };
            if (in_array($field->type, ['text', 'textarea'], true)) {
                $r[] = 'max:'.($field->type === 'text' ? 255 : 2000);
            }
            $rules["leader.custom.{$field->key}"] = $r;
            if ($field->applies_to === 'each_attendee') {
                $rules["members.*.custom.{$field->key}"] = $r;
            }
        }

        if ($form->selfie_required) {
            $rules['selfie'] = Selfie::rules();
        }

        return $rules + Turnstile::rules();
    }

    public function attributes(): array
    {
        $attrs = [
            'leader.first_name' => 'first name', 'leader.last_name' => 'last name', 'leader.phone' => 'mobile number', 'leader.email' => 'email',
            'members.*.first_name' => 'member first name', 'members.*.last_name' => 'member last name', 'members.*.phone' => 'member mobile number',
        ];
        foreach ($this->form()->fields as $f) {
            $attrs["leader.custom.{$f->key}"] = strtolower($f->label);
            $attrs["members.*.custom.{$f->key}"] = strtolower($f->label);
        }

        return $attrs;
    }

    public function messages(): array
    {
        return [
            'consent.accepted' => 'You must agree to the privacy notice to register.',
            'selfie.required' => 'Please take a selfie. It helps the gate staff check your ticket.',
            'selfie.mimes' => 'The selfie must be a photo (JPG, PNG or WebP).',
            'selfie.max' => 'The photo is too large (8 MB at most).',
        ] + Turnstile::messages();
    }
}
