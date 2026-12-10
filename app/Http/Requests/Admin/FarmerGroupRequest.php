<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\FarmerGroup;
use App\Support\NameKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class FarmerGroupRequest extends FormRequest
{
    public const MAX_PHOTO_KB = 8192;

    public function authorize(): bool
    {
        $group = $this->route('farmerGroup');

        return $group
            ? $this->user()->can('update', $group)
            : $this->user()->can('create', FarmerGroup::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => match ($this->input('is_active')) {
                '1' => true, '0' => false, default => null,
            },
        ]);
    }

    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'village_id' => ['required', 'integer', Rule::exists('villages', 'id')],
            'rw' => ['nullable', 'integer', 'min:1', 'max:255'],
            'leader_name' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
            'land_area_m2' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'land_status' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'status_note' => ['nullable', 'string', 'max:255'],
            'description_url' => ['nullable', 'url', 'max:500'],
            'land_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_PHOTO_KB],
            'leader_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_PHOTO_KB],
            'remove_land_photo' => ['nullable', 'boolean'],
            'remove_leader_photo' => ['nullable', 'boolean'],
        ];

        if ($this->user()->isAdmin()) {
            $rules['staff_ids'] = ['nullable', 'array'];
            $rules['staff_ids.*'] = ['integer', 'distinct', Rule::exists('users', 'id')->where('role', UserRole::Staff->value)];
        } else {
            // Nama & wilayah menentukan kelompok mana ini; hanya admin yang mengubahnya.
            unset($rules['name'], $rules['village_id'], $rules['rw']);
        }

        return $rules;
    }

    /** Cegah kelompok dobel: nama sama di kelurahan yang sama (RW sama, atau salah satunya kosong). */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // Staf tidak mengubah nama & wilayah; nama/kelurahan yang tidak valid sudah punya pesan sendiri.
                if (! $this->user()->isAdmin() || $validator->errors()->hasAny(['name', 'village_id', 'rw'])) {
                    return;
                }

                $current = $this->route('farmerGroup');
                $key = NameKey::of($this->input('name'));
                $rw = $this->filled('rw') ? (int) $this->input('rw') : null;

                $twin = FarmerGroup::query()
                    ->where('village_id', $this->integer('village_id'))
                    ->when($current, fn ($q) => $q->whereKeyNot($current->id))
                    ->get(['id', 'name', 'rw'])
                    ->first(fn (FarmerGroup $g) => NameKey::of($g->name) === $key && ($g->rw === null || $rw === null || $g->rw === $rw));

                if ($twin) {
                    $validator->errors()->add('name', "Kelompok \"{$twin->name}\"".($twin->rw ? " RW {$twin->rw}" : '').' sudah terdaftar di kelurahan ini.');
                }
            },
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nama kelompok',
            'village_id' => 'kelurahan',
            'rw' => 'RW',
            'leader_name' => 'nama ketua',
            'phone' => 'nomor kontak',
            'land_area_m2' => 'luas lahan',
            'land_status' => 'status lahan',
            'is_active' => 'status keaktifan',
            'status_note' => 'keterangan status',
            'description_url' => 'tautan',
            'land_photo' => 'foto lahan',
            'leader_photo' => 'foto ketua',
            'staff_ids' => 'petugas',
            'staff_ids.*' => 'petugas',
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => 'Nomor kontak hanya boleh berisi angka, spasi, +, -, dan tanda kurung.'];
    }
}
