<?php

/*
| Staff site routes (GMS_SITE=staff, ADR-0020, ADR-0022).
| Never registered on the citizen site. The staff panel registers its own
| routes (App\Providers\Filament\StaffPanelProvider) at the root of the
| staff host; plain routes added here get the network guard and no-store
| from bootstrap/app.php.
*/
