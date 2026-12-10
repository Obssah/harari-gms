<?php

use Illuminate\Support\Facades\Route;

/*
| Citizen site routes (GMS_SITE=citizen, ADR-0020, ADR-0021).
| Never registered on the staff site.
*/

Route::view('/', 'citizen.home')->name('citizen.home');
