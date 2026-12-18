<?php

namespace App\Support;

use App\Services\HflChinaMedia;
use RuntimeException;

/** Prepares private object bytes and keys from already supplied synthetic image bytes. No IO. */
final class YangChengPhotoDraft
{
    public function prepare(string $expressId,#[\SensitiveParameter] string $sourceUrl,
        #[\SensitiveParameter] string $bytes): array
    {
        if (!app()->environment(['local','testing']) || config('hfl_yangcheng.photo_review')!==true)
            throw new RuntimeException('Draft photo review disabled');
        if (trim($expressId)==='' || mb_strlen($expressId,'UTF-8')>128 || preg_match('/[\p{Cc}\p{Cf}]/u',$expressId)!==0)
            throw new RuntimeException('Invalid express identifier');
        // Validates a candidate source but deliberately never downloads it.
        YangChengQueryDraft::photoUrl($sourceUrl);
        if ($bytes==='') throw new RuntimeException('No image supplied');
        $secret=config('app.key');
        if (!is_string($secret)||strlen($secret)<32) throw new RuntimeException('Application key required');
        $scope=hash_hmac('sha256',"hfl-yc-photo-v1\0".$expressId,$secret);
        $digest=hash('sha256',$bytes);
        $prefix='draft/yangcheng/v1/'.$scope.'/'.$digest.'/';
        $out=[];
        foreach ((new HflChinaMedia())->variants($bytes) as $kind=>$jpeg) {
            $out[$kind]=['key'=>$prefix.$kind.'.jpg','bytes'=>$jpeg,'contentType'=>'image/jpeg',
                'visibility'=>'private','sha256'=>hash('sha256',$jpeg)];
        }
        // No source link, Token, filename or raw parcel identity becomes an object key.
        return $out;
    }
}
