<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePflichtstundeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $pflichtstunde = $this->route('pflichtstunde');

        // User kann eigene Pflichtstunden bearbeiten wenn sie noch nicht bestätigt/abgelehnt wurden
        // Oder wenn der User die edit Pflichtstunden Berechtigung hat
        return
            ($pflichtstunde->user_id === auth()->id() && ! $pflichtstunde->approved && ! $pflichtstunde->rejected)
            || auth()->user()->can('edit Pflichtstunden');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'start' => ['bail', 'required', 'date', 'after:2000-01-01', 'before:end', 'before:tomorrow'],
            'end' => [
                'bail',
                'required',
                'date',
                'after:2000-01-01',
                'after:start',
                'before:tomorrow',
                function ($attribute, $value, $fail) {
                    $start = $this->input('start');
                    if ($start) {
                        try {
                            $startDate = new \DateTime($start);
                            $endDate = new \DateTime($value);
                        } catch (\Exception $e) {
                            // Ungültige Datumsangaben werden bereits durch die 'date'-Regel gemeldet
                            return;
                        }
                        $diff = $startDate->diff($endDate);
                        $hours = ($diff->days * 24) + $diff->h + ($diff->i / 60);

                        if ($hours > 24) {
                            $fail('Start- und Endzeit dürfen nicht mehr als 24 Stunden auseinander liegen.');
                        }
                    }
                },
            ],
            'description' => ['required', 'string', 'max:500'],
            // user_id wird beim Update nicht akzeptiert, um ein Überschreiben zu verhindern
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'description.required' => 'Bitte geben Sie einen Grund für die Pflichtstunden an.',
            'description.max' => 'Der Grund darf maximal 500 Zeichen lang sein.',
            'start.date' => 'Bitte geben Sie ein gültiges Startdatum an.',
            'start.after' => 'Bitte geben Sie ein gültiges Startdatum an.',
            'start.before' => 'Das Startdatum muss vor dem Enddatum liegen.',
            'end.date' => 'Bitte geben Sie ein gültiges Enddatum an.',
            'end.after' => 'Das Enddatum muss nach dem Startdatum liegen.',
        ];
    }
}
