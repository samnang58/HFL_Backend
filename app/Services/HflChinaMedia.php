<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

class HflChinaMedia
{
    public const LIMIT = 8388608;
    public function host(string $url): string
    {
        $host=(string)config('hfl_exchange.image_host');
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !str_contains($host,'.') || filter_var($host,FILTER_VALIDATE_IP)
            || !str_starts_with($url,'https://'.$host.'/')
            || !filter_var($url,FILTER_VALIDATE_URL) || str_contains($url,'#')
            || str_contains($url,chr(92)) || strlen($url)>2048) {
            throw new RuntimeException('Invalid source');
        }
        return $host;
    }

    public function fetch(string $url): string
    {
        $host=$this->host($url);
        $ip=gethostbyname($host);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) {
            throw new RuntimeException('Source unavailable');
        }
        $data='';
        $ch=curl_init($url);
        curl_setopt_array($ch,[
            CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_RESOLVE=>[$host.':443:'.$ip], CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20,
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use (&$data) {
                if (strlen($data)+strlen($chunk)>self::LIMIT) return 0;
                $data.=$chunk;
                return strlen($chunk);
            }
        ]);
        if (curl_exec($ch)!==true || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200 || $data==='') {
            throw new RuntimeException('Download failed');
        }
        return $data;
    }

    public function variants(string $bytes): array
    {
        if (strlen($bytes)>self::LIMIT) throw new RuntimeException('Image too large');
        $meta=@getimagesizefromstring($bytes);
        if (!$meta || !in_array($meta[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true)
            || min($meta[0],$meta[1])<1 || max($meta[0],$meta[1])>8192
            || $meta[0]*$meta[1]>12000000) throw new RuntimeException('Invalid image');
        $src=@imagecreatefromstring($bytes);
        if (!$src) throw new RuntimeException('Decode failed');
        $result=[];
        foreach (['full'=>2400,'thumb'=>320] as $kind=>$limit) {
            $scale=min(1,$limit/max($meta[0],$meta[1]));
            $w=max(1,(int)round($meta[0]*$scale));
            $h=max(1,(int)round($meta[1]*$scale));
            $out=imagecreatetruecolor($w,$h);
            imagefill($out,0,0,imagecolorallocate($out,255,255,255));
            if (!imagecopyresampled($out,$src,0,0,0,0,$w,$h,$meta[0],$meta[1])) throw new RuntimeException('Resize failed');
            ob_start();
            try {
                if (!imagejpeg($out,null,$kind==='full'?88:76)) throw new RuntimeException('JPEG failed');
                $result[$kind]=ob_get_contents();
            } finally { ob_end_clean(); }
            if (!$result[$kind]) throw new RuntimeException('Empty image');
            unset($out);
        }
        return $result;
    }

    public function upload(string $key,string $bytes): void
    {
        $cfg=config('filesystems.disks.s3');
        if (!\App\Support\HflExchange::storage() || ($cfg['driver']??null)!=='s3'
            || empty($cfg['bucket']) || (!empty($cfg['endpoint']) && !str_starts_with($cfg['endpoint'],'https://'))
            || ($cfg['visibility']??'private')!=='private') throw new RuntimeException('Private S3 required');
        // Bucket must enforce private access. Omit explicit ACLs for ACL-disabled providers.
        if (!Storage::disk('s3')->put($key,$bytes,['ContentType'=>'image/jpeg','CacheControl'=>'private, max-age=300'])) {
            throw new RuntimeException('Storage unavailable');
        }
    }
}
