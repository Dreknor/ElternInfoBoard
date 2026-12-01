<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePollRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->user()->can('create polls');
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'poll_name' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'ends' => ['required', 'date', 'after:today'],
            'anonymous' => ['nullable', 'boolean'],
            // Neu: mehrere Fragen (questions[i][question|max_number|options][]); alt: max_number + options[]
            'questions' => ['nullable', 'array'],
            'questions.*.question' => ['nullable', 'string', 'max:240'],
            'questions.*.max_number' => ['nullable', 'integer', 'min:1'],
            'questions.*.options' => ['nullable', 'array'],
            'questions.*.options.*' => ['nullable', 'string', 'max:240'],
            'max_number' => ['nullable', 'integer', 'min:1'],
            'options' => ['nullable', 'array'],
        ];
    }

    /**
     * Fragen und Antworten prüfen (mind. eine Frage, je Frage ≥ 2 Antworten, Höchstzahl passend).
     */
    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator) {
                // Nach der ersten Stimme werden Fragen nicht mehr gesendet und nicht geändert
                $poll = $this->route('poll');
                if ($poll instanceof \App\Model\Poll && $poll->votes()->exists()) {
                    return;
                }

                $questions = \App\Services\PollService::questionsFromInput($this->all());
                foreach (\App\Services\PollService::questionErrors($questions) as $field => $message) {
                    $validator->errors()->add($field, $message);
                }
            },
        ];
    }
}
