@props(['page'])
{{-- The icon of one of the site's own pages (A27/A29), the same on the list and beside each page (design refresh, issue #990). --}}
<x-citizen.icon :name="match ($page) {
    'rights' => 'rights',
    'what_counts' => 'file',
    'whistleblower' => 'mask',
    'privacy' => 'lock',
    'help' => 'help',
    'accessibility' => 'access',
    default => 'file',
}" />
