<?php

/*
| Layer rules from architecture.md §4.1 (ADR-0001, ADR-0022). Rules about
| namespaces that do not exist yet pass trivially and start biting as soon
| as code lands there.
|
| Each rule names one namespace. Pest passes a whole expectation when any
| namespace in a list does not exist yet, which would hide breaches in the
| ones that do; so lists are expanded into one rule per namespace.
*/

arch('PHP preset: no debugging leftovers or deprecated functions')
    ->preset()->php();

arch('security preset: no eval, weak hashes or insecure randomness')
    ->preset()->security();

arch('no debugging helpers anywhere in the app')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r', 'error_log'])
    ->not->toBeUsed();

foreach (['App\Http', 'App\Filament', 'App\Jobs', 'App\Console'] as $entryPoints) {
    arch("rule 1: {$entryPoints} never writes SQL itself")
        ->expect($entryPoints)
        ->not->toUse('Illuminate\Support\Facades\DB')
        ->not->toUse('Illuminate\Database\Query\Builder');
}

foreach (['App\Domain', 'App\Actions', 'App\Audit'] as $inner) {
    arch("{$inner} does not depend on the web layer")
        ->expect($inner)
        ->not->toUse('Illuminate\Http\Request')
        ->not->toUse('App\Http')
        ->not->toUse('Filament');
}

// Firebase\JWT checks the Fayda ID token (EsignetClient, #386): an outside
// service's protocol, so it stays in the adapter too. Name a package by
// its own namespace as Composer maps it: Pest matches nothing on a bare
// "Firebase", so that rule could never fail (issue #635).
foreach (['Aws', 'Kreait', 'Google', 'Twilio', 'OpenAI', 'Vault', 'Firebase\JWT'] as $sdk) {
    arch("rule 6: the {$sdk} SDK is used only in adapters")
        ->expect($sdk)
        ->toOnlyBeUsedIn('App\Adapters');
}

arch('the site switch is an enum')
    ->expect('App\Support\Site')
    ->toBeEnum();

arch('architecture.md §4.1 rule 3: one audit writer, final, and events that cannot change')
    ->expect('App\Audit\AuditWriter')->toBeFinal()
    ->and('App\Audit\AuditEvent')->toBeReadonly()->toBeFinal();
