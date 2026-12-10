<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Support\Carbon;

class DatePickerPaste
{
    public static function configure(DatePicker $datePicker): void
    {
        $datePicker
            ->hintAction(fn (DatePicker $component): ?Action => $component->isNative() ? self::pasteAction($component) : null)
            ->extraAlpineAttributes(
                fn (DatePicker $component): array => $component->isNative() ? [] : self::pasteAttributes(),
                merge: true,
            );
    }

    private static function pasteAction(DatePicker $datePicker): Action
    {
        return Action::make('pasteGregorianDate')
            ->label(__('date_picker.paste.action'))
            ->icon('heroicon-o-clipboard-document')
            ->visible(fn (): bool => ! $datePicker->isDisabled() && ! $datePicker->isReadOnly())
            ->modalWidth(Width::Small)
            ->modalSubmitActionLabel(__('date_picker.paste.apply'))
            ->schema([
                TextInput::make('date')
                    ->label(__('date_picker.paste.date'))
                    ->helperText(__('date_picker.paste.help'))
                    ->autofocus()
                    ->maxLength(64)
                    ->required(),
            ])
            ->action(function (array $data, Action $action) use ($datePicker): void {
                if ($datePicker->isDisabled() || $datePicker->isReadOnly()) {
                    $action->halt();
                }

                $date = self::parseDate($data['date']);

                if ($date === null || ! self::isAllowed($datePicker, $date)) {
                    Notification::make()->title(__('date_picker.paste.invalid'))->warning()->send();
                    $action->halt();
                }

                $datePicker->rawState($date->format($datePicker->getInternalFormat()))->callAfterStateUpdated();
            });
    }

    private static function parseDate(string $text): ?Carbon
    {
        $text = preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text) ?? '';
        $text = trim(strtr($text, array_combine(
            mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'),
            str_split('01234567890123456789'),
        )));

        if (preg_match('~^([1-9]\d{3})([/-])(\d{1,2})\2(\d{1,2})$~D', $text, $parts)) {
            [, $year, , $month, $day] = $parts;
        } elseif (preg_match('~^(\d{1,2})([/-])(\d{1,2})\2([1-9]\d{3})$~D', $text, $parts)) {
            [, $day, , $month, $year] = $parts;
        } else {
            return null;
        }

        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        return Carbon::createMidnightDate((int) $year, (int) $month, (int) $day);
    }

    private static function isAllowed(DatePicker $datePicker, Carbon $date): bool
    {
        $minimum = $datePicker->getMinDate();
        $maximum = $datePicker->getMaxDate();

        return ($minimum === null || $date->greaterThanOrEqualTo(Carbon::parse($minimum)->startOfDay()))
            && ($maximum === null || $date->lessThanOrEqualTo(Carbon::parse($maximum)->startOfDay()))
            && ! collect($datePicker->getDisabledDates())->contains(fn ($disabledDate): bool => $date->isSameDay($disabledDate));
    }

    private static function pasteAttributes(): array
    {
        return [
            'data-paste-error' => e(__('date_picker.paste.invalid')),
            'x-on:paste' => <<<'JS'
                (() => {
                    if (!$refs.button?.contains($event.target) || $refs.button.disabled || !focusedDate) return

                    $event.preventDefault()

                    const text = ($event.clipboardData?.getData('text/plain') ?? '')
                        .replace(/[\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/g, '')
                        .replace(/[٠-٩]/g, digit => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
                        .replace(/[۰-۹]/g, digit => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit))
                        .trim()

                    const yearFirst = text.match(/^([1-9]\d{3})([/-])(\d{1,2})\2(\d{1,2})$/)
                    const dayFirst = text.match(/^(\d{1,2})([/-])(\d{1,2})\2([1-9]\d{3})$/)
                    const [year, month, day] = yearFirst
                        ? [yearFirst[1], yearFirst[3], yearFirst[4]].map(Number)
                        : [dayFirst?.[4], dayFirst?.[3], dayFirst?.[1]].map(Number)
                    const date = focusedDate.date(1).year(year).month(month - 1).date(day)

                    if (date.year() !== year || date.month() !== month - 1 || date.date() !== day || dateIsDisabled(date)) {
                        new window.FilamentNotification().title($el.dataset.pasteError).warning().send()
                        return
                    }

                    setState(date)
                })()
                JS,
        ];
    }
}
