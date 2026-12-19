<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Snapshot\Section;

/**
 * The sections in the order they run. Later sections may read the data of
 * earlier ones from the snapshot.
 */
final class SectionRegistry
{
    /** @var list<class-string<Section>> */
    public const CLASSES = [
        ActivitySection::class,
        CodebaseSection::class,
        DependenciesSection::class,
        ComposerSecuritySection::class,
        NpmSecuritySection::class,
        SupportSection::class,
        SecretsSection::class,
        CodeSecuritySection::class,
        CryptoSection::class,
        SensitiveDataSection::class,
        DbEncryptionSection::class,
    ];
}
