<?php

namespace Jtargosz\Wrapped\Git;

enum RepositoryState: string
{
    case Ready = 'ready';
    case Empty = 'empty';
    case NotARepository = 'not-a-repository';
    case GitMissing = 'git-missing';
    case DubiousOwnership = 'dubious-ownership';
    case Failed = 'failed';
}
