<?php

namespace App\Http\Requests\Admin;

use App\Enums\HarvestOutcome;
use App\Enums\LossCause;
use App\Enums\SectorType;
use App\Models\Harvest;
use App\Models\Production;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Form satu kali panen / produksi: tanggal, kondisi (normal / gagal
 * sebagian / gagal total), penyaluran hasil, foto, dan apakah tanaman masih
 * akan dipanen lagi.
 */
class HarvestRequest extends FormRequest
{
    public const MAX_PHOTO_KB = 8192;

    public function authorize(): bool
    {
        return $this->harvest()
            ? $this->user()->can('update', $this->harvest())
            : $this->user()->can('update', $this->production());
    }

    public function sectorType(): SectorType
    {
        return $this->route('sector');
    }

    public function production(): Production
    {
        return $this->route('production');
    }

    /** Null saat mencatat panen baru. */
    public function harvest(): ?Harvest
    {
        return $this->route('harvest');
    }

    public function outcome(): HarvestOutcome
    {
        return HarvestOutcome::tryFrom((string) $this->input('outcome')) ?? HarvestOutcome::Normal;
    }

    protected function prepareForValidation(): void
    {
        $sector = $this->sectorType();

        if (! $sector->tracksCropFailure()) {
            $this->merge(['outcome' => HarvestOutcome::Normal->value, 'loss_cause' => null, 'lost_quantity' => null]);
        } elseif (! $this->filled('outcome')) {
            $this->merge(['outcome' => HarvestOutcome::Normal->value]);
        }

        // Sekali panen (atau sektor yang tidak dipanen berulang): panen ini menutup siklusnya.
        if (! $this->production()->harvestsRepeatedly($sector)) {
            $this->merge(['harvest_completed' => '1']);
        }
    }

    public function rules(): array
    {
        $sector = $this->sectorType();
        $production = $this->production();
        $totalLoss = $this->outcome() === HarvestOutcome::TotalLoss;

        $rules = [
            'harvest_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'outcome' => ['required', Rule::enum(HarvestOutcome::class)],
            'loss_cause' => [Rule::requiredIf($this->outcome()->isLoss()), 'nullable', Rule::enum(LossCause::class)],
            'lost_quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes' => [Rule::requiredIf($this->input('loss_cause') === LossCause::Other->value), 'nullable', 'string', 'max:500'],
            'harvest_completed' => ['required', 'boolean'],
            'harvest_head_count' => [Rule::requiredIf($sector->tracksHeadCount() && ! $totalLoss), 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'selling_price' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            // Wajib saat pertama kali mencatat; panen berikutnya boleh tanpa foto.
            'photo' => [Rule::requiredIf($production->image === null && $this->harvest()?->image === null), 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_PHOTO_KB],
            'distributions' => [Rule::requiredIf(! $totalLoss), 'array'],
            'fertilizer' => ['nullable', 'array'],
            'fertilizer.name' => ['nullable', 'string', 'max:150'],
            'fertilizer.quantity' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'fertilizer.applied_date' => ['nullable', 'date_format:Y-m-d'],
        ];

        if ($production->start_date) {
            $rules['harvest_date'][] = 'after_or_equal:'.$production->start_date->toDateString();
        }

        foreach ($sector->recipientCategoryCodes() as $code) {
            $rules["distributions.{$code}"] = ['nullable', 'array'];
            $rules["distributions.{$code}.quantity"] = ['nullable', 'numeric', 'min:0', 'max:999999999'];
            $rules["distributions.{$code}.household_count"] = ['nullable', 'integer', 'min:0', 'max:4294967295'];
            $rules["distributions.{$code}.person_count"] = ['nullable', 'integer', 'min:0', 'max:4294967295'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        $term = strtolower($this->sectorType()->harvestTerm());
        $attributes = [
            'harvest_date' => 'tanggal '.$term,
            'outcome' => 'kondisi '.$term,
            'loss_cause' => 'penyebab',
            'lost_quantity' => 'perkiraan hasil yang hilang',
            'notes' => 'keterangan',
            'harvest_completed' => 'status tanaman',
            'harvest_head_count' => 'jumlah ekor',
            'selling_price' => 'total harga jual',
            'photo' => 'foto',
            'fertilizer.name' => 'jenis pupuk',
            'fertilizer.quantity' => 'jumlah pupuk',
            'fertilizer.applied_date' => 'tanggal pemupukan',
        ];

        foreach ($this->sectorType()->recipientCategoryCodes() as $code) {
            $attributes["distributions.{$code}.quantity"] = 'jumlah';
            $attributes["distributions.{$code}.household_count"] = 'jumlah KK';
            $attributes["distributions.{$code}.person_count"] = 'jumlah orang';
        }

        return $attributes;
    }

    public function messages(): array
    {
        $term = strtolower($this->sectorType()->harvestTerm());

        return [
            'harvest_date.after_or_equal' => 'Tanggal '.$term.' tidak boleh sebelum '.strtolower($this->sectorType()->startDateLabel()).' ('.format_date($this->production()->start_date).').',
            'harvest_date.before_or_equal' => 'Tanggal '.$term.' tidak boleh melewati hari ini.',
            'loss_cause.required' => 'Pilih penyebab gagal '.$term.'.',
            'notes.required' => 'Jelaskan penyebabnya di keterangan.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $rows = (array) $this->input('distributions', []);
                $unknown = array_diff(array_keys($rows), $this->sectorType()->recipientCategoryCodes());

                if ($unknown !== []) {
                    $validator->errors()->add('distributions', 'Kategori penyaluran tidak dikenal.');

                    return;
                }

                if ($this->outcome() === HarvestOutcome::TotalLoss) {
                    return;
                }

                $total = array_sum(array_map(fn ($row) => (float) ($row['quantity'] ?? 0), $rows));
                if ($total <= 0) {
                    $validator->errors()->add('distributions', 'Isi minimal satu jumlah penyaluran (konsumsi pribadi, dibagikan, atau dijual). Jumlah panen dihitung dari totalnya. Bila tidak ada hasil yang bisa dimanfaatkan, pilih kondisi "Gagal total".');
                }

                if ((float) ($rows['DIJUAL']['quantity'] ?? 0) > 0 && ! $this->filled('selling_price')) {
                    $validator->errors()->add('selling_price', 'Total harga jual wajib diisi karena ada hasil yang dijual.');
                }
            },
        ];
    }
}
