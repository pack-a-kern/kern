<?php

declare(strict_types=1);

namespace Kern\Operations\Tasks;

/**
 * One argument an {@see \Kern\Operations\Tasks\OperationTask} accepts, in a form the run
 * dialog can render and the controller can validate from the same declaration.
 *
 * Every type here is *constrained*, and that is the property that matters — there is no free-text
 * case:
 *
 *  - `integer` is bounded by a declared range, and may be optional;
 *  - `choice` is a closed set of values;
 *  - `date` is a calendar date, `YYYY-MM-DD`, and may be left out.
 *
 * `commandKey` exists because an artisan option is addressed as `--type` while a form field cannot
 * be. The screen and the JSON use `name`; {@see \Kern\Operations\Jobs\RunOperationTask} maps
 * to `commandKey` when it calls the command.
 */
final readonly class TaskArgument
{
    public const string TYPE_INTEGER = 'integer';
    public const string TYPE_CHOICE = 'choice';
    public const string TYPE_DATE = 'date';

    /**
     * @param  list<string>  $options
     */
    private function __construct(
        public string $name,
        public string $commandKey,
        public string $type,
        public ?int $min = null,
        public ?int $max = null,
        public array $options = [],
        public bool $required = true,
    ) {
    }

    /** A whole number within a range — an act's number, a year, a portal id. */
    public static function integer(string $name, string $commandKey, int $min, int $max, bool $required = true): self
    {
        return new self(name: $name, commandKey: $commandKey, type: self::TYPE_INTEGER, min: $min, max: $max, required: $required);
    }

    /** A date, `YYYY-MM-DD`, which the operator may leave empty. */
    public static function date(string $name, string $commandKey): self
    {
        return new self(name: $name, commandKey: $commandKey, type: self::TYPE_DATE, required: false);
    }

    /**
     * @param  list<string>  $options
     */
    public static function choice(string $name, string $commandKey, array $options): self
    {
        return new self(name: $name, commandKey: $commandKey, type: self::TYPE_CHOICE, options: $options);
    }

    /**
     * @return array{name: string, type: string, min: int|null, max: int|null, options: list<string>, required: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'min' => $this->min,
            'max' => $this->max,
            'options' => $this->options,
            'required' => $this->required,
        ];
    }
}
