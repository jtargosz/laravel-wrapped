<?php

namespace Jtargosz\Wrapped\Snapshot;

enum SectionStatus: string
{
    /** All data was read. */
    case Ok = 'ok';

    /** Some data is missing, e.g. a time limit was hit. The notes say why. */
    case Partial = 'partial';

    /** The section does not apply, e.g. no history or --offline. */
    case Skipped = 'skipped';

    /** The section threw; the other sections still ran. */
    case Error = 'error';
}
