<?php

namespace App\Domain\Evidence;

enum EvidenceKind: string
{
    case File = 'file';
    case VoiceNote = 'voice_note';
    case PaperScan = 'paper_scan';
}
