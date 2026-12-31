<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class DeleteWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('delete', $this->workspace());
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', Rule::in([$this->workspace()->slug])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmation.required' => 'Type '.$this->workspace()->slug.' to confirm.',
            'confirmation.in' => 'That doesn’t match. Type '.$this->workspace()->slug.' to confirm.',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $rented = app(Extensions::class)->rentedServers($this->workspace());
            if ($rented !== []) {
                $validator->errors()->add('confirmation', __('You still rent servers here: :names. Delete them first.', ['names' => implode(', ', $rented)]));
            }
        }];
    }

    private function workspace(): Workspace
    {
        /** @var Workspace */
        return $this->route('workspace');
    }
}
