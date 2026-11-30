<?php

namespace App\Models\Concerns;

/**
 * Serialize calendar-date attributes as plain `Y-m-d` strings.
 *
 * Laravel serializes `date` casts as UTC ISO-8601 timestamps, so with the app
 * running in Asia/Jakarta (UTC+7) midnight of 1 Aug becomes
 * `2026-07-31T17:00:00.000000Z`. A web form that echoes that value back saves
 * the previous day, and `<input type="date">` cannot display it at all.
 *
 * Only the array / JSON form changes: reading, writing and storing these
 * attributes keep the regular `date` cast behaviour.
 */
trait SerializesDateOnlyAttributes
{
    /**
     * The `date`-cast attributes to serialize as `Y-m-d`.
     *
     * @return array<int, string>
     */
    abstract protected function dateOnlyAttributes(): array;

    /**
     * Convert the model's attributes to an array.
     *
     * @return array<string, mixed>
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($this->dateOnlyAttributes() as $key) {
            if (isset($attributes[$key])) {
                $attributes[$key] = $this->getAttribute($key)->toDateString();
            }
        }

        return $attributes;
    }
}
