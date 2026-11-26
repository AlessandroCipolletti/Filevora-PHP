<?php

declare(strict_types=1);

namespace Filevora\Model;

enum UploadState: string
{
    case Uploading = 'uploading';
    case Authorized = 'authorized';
    case Verified = 'verified';
    case Expired = 'expired';
}
