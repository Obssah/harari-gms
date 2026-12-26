<?php

use App\Models\StaffUser;
use Livewire\Component;

/*
| What a staff page keeps in its Livewire state goes to the browser in the
| page's snapshot and comes back on every request. The threat model's
| §6.3 row "Livewire component state" (TM-5.2) says those properties hold
| ids only, and sensitive fields are loaded by the action that shows them.
| So every public property a GMS page declares is a typed string, int,
| float or bool (nullable is fine): no model, collection, array or untyped
| property, which could carry case data into the snapshot. Filament's own
| properties (form data, mounted actions) are Filament's, reviewed with
| each upgrade (tests/Architecture/FilamentUpgradeReviewTest.php).
*/

function lwsRoot(string $path): string
{
    return dirname(__DIR__, 2).'/'.$path;
}

/** @return list<class-string<Component>> */
function lwsComponents(): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(lwsRoot('app/Filament'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(lwsRoot('app/'))));
        if (class_exists($class) && is_subclass_of($class, Component::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $found[] = $class;
        }
    }
    sort($found);

    return $found;
}

/**
 * Properties that Filament's and Livewire's own traits put on a page,
 * such as a table's filters and search.
 *
 * @return list<string>
 */
function lwsVendorTraitProperties(ReflectionClass $class): array
{
    $names = [];
    $traits = [];
    for ($c = $class; $c !== false; $c = $c->getParentClass()) {
        array_push($traits, ...array_values($c->getTraits()));
    }
    while ($traits !== []) {
        $trait = array_pop($traits);
        array_push($traits, ...array_values($trait->getTraits()));
        if (str_starts_with((string) $trait->getFileName(), lwsRoot('vendor/'))) {
            foreach ($trait->getProperties() as $property) {
                $names[] = $property->getName();
            }
        }
    }

    return $names;
}

/** @return list<string> */
function lwsProblems(string $class): array
{
    $problems = [];
    $reflection = new ReflectionClass($class);
    $vendor = lwsVendorTraitProperties($reflection);
    foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $file = $property->getDeclaringClass()->getFileName();
        if ($property->isStatic() || $file === false || str_starts_with($file, lwsRoot('vendor/')) || in_array($property->getName(), $vendor, true)) {
            continue;
        }
        $type = $property->getType();
        $name = $class.'::$'.$property->getName();
        if (! $type instanceof ReflectionNamedType) {
            $problems[] = $name.' has no single named type';

            continue;
        }
        if (! in_array($type->getName(), ['string', 'int', 'float', 'bool'], true)) {
            $problems[] = $name.' is '.$type->getName();
        }
    }

    return $problems;
}

it('finds the staff and admin pages', function () {
    expect(lwsComponents())->toContain('App\Filament\Pages\CasePage', 'App\Filament\Pages\DeskFilingPage', 'App\Filament\Admin\Pages\AuditLogPage')
        ->and(count(lwsComponents()))->toBeGreaterThan(40);
});

it('keeps only scalars in the public state of every GMS page (threat model §6.3, TM-5.2)', function () {
    $problems = [];
    foreach (lwsComponents() as $class) {
        array_push($problems, ...lwsProblems($class));
    }

    expect($problems)->toBe([]);
});

it('names a page that would put an array, a model or an untyped value in its state', function () {
    $bad = new class extends Component
    {
        public string $case = '';

        public ?int $page = null;

        public array $rows = [];

        public ?StaffUser $who = null;

        public $loose;

        public function render(): string
        {
            return '<div></div>';
        }
    };

    expect(array_map(fn (string $p): string => substr($p, strpos($p, '::') + 2), lwsProblems($bad::class)))
        ->toBe(['$rows is array', '$who is App\Models\StaffUser', '$loose has no single named type']);
});

/*
| A public property can be changed by the browser on any request unless it
| carries #[Locked] (issue #1050). A page keeps an id, a filter or a result
| it set itself; a changed one would point an action at another case or show
| another figure. The database refuses what the staff member may not do, but
| the page should not take the change at all. Only properties a form binds,
| listed with why, may be written by the browser; they are validated by the
| form before use.
*/

/** Public properties a form writes, with why: Class::$name => reason. */
const LWS_BROWSER_WRITTEN = [
    'App\Filament\Auth\AcceptInvitation::$password' => 'the joiner types it; the form checks it and the page clears it after each try',
    'App\Filament\Auth\AcceptInvitation::$passwordConfirmation' => 'the same, typed again',
    'App\Filament\Admin\Pages\HolidayCalendarPage::$year' => 'which Ethiopian year to show; the person steps to any year, and the holidays read are those their roles may see',
    'App\Filament\Pages\CaseWorkspacePage::$reference' => 'the case number the person types; open() checks its length and looks it up in their RLS context, so any value finds only a case they may open',
];

/** @return list<string> */
function lwsUnlocked(string $class): array
{
    $unlocked = [];
    $reflection = new ReflectionClass($class);
    $vendor = lwsVendorTraitProperties($reflection);
    foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $file = $property->getDeclaringClass()->getFileName();
        if ($property->isStatic() || $file === false || str_starts_with($file, lwsRoot('vendor/')) || in_array($property->getName(), $vendor, true)) {
            continue;
        }
        if ($property->getAttributes(Livewire\Attributes\Locked::class) === []) {
            $unlocked[] = $property->getDeclaringClass()->getName().'::$'.$property->getName();
        }
    }

    return $unlocked;
}

it('locks every public property a GMS page sets itself, so the browser cannot change it (issue #1050)', function () {
    $unlocked = [];
    foreach (lwsComponents() as $class) {
        array_push($unlocked, ...lwsUnlocked($class));
    }

    expect(array_values(array_diff(array_unique($unlocked), array_keys(LWS_BROWSER_WRITTEN))))->toBe([])
        ->and(array_values(array_diff(array_keys(LWS_BROWSER_WRITTEN), $unlocked)))->toBe([]);
});

it('names a page property the browser could change', function () {
    $bad = new class extends Component
    {
        #[Livewire\Attributes\Locked]
        public string $case = '';

        public ?string $filedCaseId = null;

        public function render(): string
        {
            return '<div></div>';
        }
    };

    expect(array_map(fn (string $p): string => substr($p, strpos($p, '::') + 2), lwsUnlocked($bad::class)))->toBe(['$filedCaseId']);
});

/**
 * Each TextInput and Textarea in app/Filament, with the chain of calls that
 * makes it, read from the source up to the comma, bracket or semicolon that
 * ends it.
 *
 * @return list<array{string, string, string}> [file, field, chain]
 */
function lwsTextFields(): array
{
    $fields = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(lwsRoot('app/Filament'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        preg_match_all('/\b(TextInput|Textarea)::make\(/', $source, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$match, $offset]) {
            $start = $offset + strlen($match);
            $depth = 1;
            $i = $start;
            for ($n = strlen($source); $i < $n; $i++) {
                $c = $source[$i];
                if ($c === '(' || $c === '[' || $c === '{') {
                    $depth++;
                } elseif ($c === ')' || $c === ']' || $c === '}') {
                    $depth--;
                    if ($depth < 0) {
                        break;
                    }
                } elseif (($c === ',' || $c === ';') && $depth === 0) {
                    break;
                }
            }
            $chain = substr($source, $start, $i - $start);
            $fields[] = [substr($file->getPathname(), strlen(lwsRoot(''))), substr($chain, 0, (int) strpos($chain, ')')), $chain];
        }
    }

    return $fields;
}

it('bounds every text field of both panels: a length, a pattern, a number or the same as a bounded field', function () {
    $fields = lwsTextFields();
    $unbounded = [];
    foreach ($fields as [$file, $field, $chain]) {
        if (preg_match('/->(maxLength|length|regex|numeric|integer|same)\(/', $chain) !== 1) {
            $unbounded[] = $file.': '.$field;
        }
    }

    expect(count($fields))->toBeGreaterThan(100)
        ->and($unbounded)->toBe([]);
});
