<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class createAbfrageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->user()->can('create posts');
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'description' => ['required', 'string'],
            'ende' => ['required', 'date', 'after:today'],
            'max_number' => ['required', 'integer', 'min:0'],
            'min_number' => ['nullable', 'integer', 'min:0'],
            'options' => ['required', 'array', 'min:2'],
            'types' => ['required', 'array', 'min:2'],
            'required' => ['required', 'array', 'min:2'],
            'empfaenger' => ['required', 'exists:users,email'],
            'pflicht' => ['integer', 'nullable', 'max:1'],
            'multiple' => ['integer', 'nullable', 'max:1'],
            // Rückmeldung pro Kind (Default), pro Familie oder pro Person (E2)
            'scope' => ['nullable', 'in:person,family,child'],

        ];
    }

    /**
     * Mindest- und Höchstzahl müssen zur Zahl der ausgefüllten Auswahl-Antworten passen.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $types = (array) $this->input('types', []);
                $options = (array) $this->input('options', []);

                $filled = collect($options)->filter(fn ($value) => trim((string) $value) !== '');
                if ($filled->count() < 2) {
                    $validator->errors()->add('options', 'Bitte mindestens zwei Antworten ausfüllen.');
                }

                $checks = $filled->keys()->filter(fn ($key) => ($types[$key] ?? 'check') === 'check')->count();
                $min = (int) $this->input('min_number', 0);
                $max = (int) $this->input('max_number', 0);

                if ($max > 0 && $max > $checks) {
                    $validator->errors()->add('max_number', "Die Höchstzahl darf höchstens {$checks} sein – so viele Auswahl-Antworten gibt es.");
                }
                if ($min > $checks) {
                    $validator->errors()->add('min_number', "Die Mindestzahl darf höchstens {$checks} sein – so viele Auswahl-Antworten gibt es.");
                }
                if ($max > 0 && $min > $max) {
                    $validator->errors()->add('min_number', 'Die Mindestzahl darf nicht größer als die Höchstzahl sein.');
                }
            },
        ];
    }
}
