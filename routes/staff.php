<?php

use Illuminate\Support\Facades\Route;

/*
| Staff site routes (GMS_SITE=staff, ADR-0020, ADR-0022).
| Never registered on the citizen site. The Filament panels and the staff
| network guard arrive with issue #47.
*/

Route::view('/', 'staff.home')->name('staff.home');
