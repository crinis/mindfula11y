<?php
declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

namespace MindfulMarkup\MindfulA11y\Enum;

enum AltTextDemandAuthorizationFailure
{
    case NO_PAGE_ACCESS;
    case NO_FILE_ACCESS;
    /** The demand no longer describes its target: a row changed, moved or is gone since it was issued. */
    case INVALID_SNAPSHOT;
    /** The user may not edit the record or the file reference the text is saved to. */
    case NO_RECORD_ACCESS;
    case NO_FILE_MOUNT_ACCESS;
}
