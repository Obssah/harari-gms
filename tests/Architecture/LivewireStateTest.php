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
