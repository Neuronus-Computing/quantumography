<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\EncryptedFile;
use Auth;
class QuantumographyController extends Controller
{
    public $filename ='';
    public function index(){
        $pageTitle = "Quantumography";
        $userData= session()->get('userData') ?? null;
        return view('quantumography.index', compact('pageTitle','userData'));
    }
    public function uploadFile(Request $request)
    {
        $request->validate([
            'file' => 'required',
        ]);
        $file = $request->file('file');
        $originalFileName = $file->getClientOriginalName();
        $fileName = time() . '_' . str_replace(' ', '_', $originalFileName);
        $filePath="";
        if($request->type === 'cover'){
            $filePath = $file->storeAs('cover_files', $fileName, 'public');
        }
        if($request->type === 'secret'){
            $filePath = $file->storeAs('secret_files', $fileName, 'public');
        }
        return response()->json(['image_url' => $filePath
        ], 200)
        ->header('Access-Control-Allow-Origin', '*')
        ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
        ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
    }
    public function encode(Request $request)
    {
        $validator = Validator::make($request->all(),[
            'original'    => 'required|string',
            'secret_file' => 'required|string',
            'password'    => 'nullable|min:6',
        ]);
        if ($validator->fails()) {
            return response()->json([
                "message" => "false.",
                "success" => false,
                'errors'  => $validator->errors()
            ], 422);
        }
        try {
            $coverPath = storage_path('app/public/' . $request->original);
            if (!file_exists($coverPath)) {
                return response()->json(['error' => 'Cover file not found'], 404);
            }
            $img = $this->loadCoverAsGdTruecolor($coverPath);
            if (!$img) {
                $ext = strtolower(pathinfo($coverPath, PATHINFO_EXTENSION));
                if (in_array($ext, ['heic','heif']) && !extension_loaded('imagick')) {
                    return response()->json(['error' => 'HEIC support requires Imagick extension'], 500);
                }
                return response()->json(['error' => 'Unsupported/invalid cover image'], 415);
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $secretPath = storage_path('app/public/' . $request->secret_file);
            if (!file_exists($secretPath)) {
                imagedestroy($img);
                return response()->json(['error' => 'Secret file not found'], 404);
            }
            $secretBytes = file_get_contents($secretPath);
            $secretSize  = strlen($secretBytes);
            $originalFileName = basename($request->secret_file);
            $password = (string)($request->get('password') ?? '');
            $key = hash('sha256', $password, true); 
            $iv  = "1234567812345678";
            $plain = $originalFileName . '|compressed|' . $secretBytes;
            $cipherRaw = openssl_encrypt($plain, 'AES-256-CFB', $key, OPENSSL_RAW_DATA, $iv);
            if ($cipherRaw === false) {
                imagedestroy($img);
                return response()->json(['error' => 'Encryption failed'], 500);
            }
            $cipherBits = $this->bytesToBits($cipherRaw);
            $beginBits  = $this->textBinASCII2('stego');
            $signBits   = $this->textBinASCII2('gravitation');
            $lenBits    = $this->textBinASCII2((string)strlen($cipherBits));
            $payloadBits = $beginBits . $lenBits . $signBits . $cipherBits;
            $neededBits  = strlen($payloadBits);
            $capacityBits = $w * $h * 3;
            // if ($neededBits > $capacityBits) {
            //     imagedestroy($img);
            //     return response()->json([
            //         'error' => 'Secret file too large for this cover image.',
            //         'needed_bits' => $neededBits,
            //         'capacity_bits' => $capacityBits,
            //     ], 413);
            // }
            $bitIndex = 0;
            for ($x = 0; $x < $w; $x++) {
                for ($y = 0; $y < $h; $y++) {
                    if ($bitIndex >= $neededBits) break 2;

                    $rgb = imagecolorat($img, $x, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;

                    $r = ($r & 0xFE) | (int)$payloadBits[$bitIndex++];
                    if ($bitIndex < $neededBits) $g = ($g & 0xFE) | (int)$payloadBits[$bitIndex++];
                    if ($bitIndex < $neededBits) $b = ($b & 0xFE) | (int)$payloadBits[$bitIndex++];

                    $newColor = ($r << 16) | ($g << 8) | $b;
                    imagesetpixel($img, $x, $y, $newColor);
                }
            }
            $dir = storage_path('app/public/encrypted_files/');
            if (!file_exists($dir)) mkdir($dir, 0755, true);
            $name = 'IMG_' . str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT) . '.png';
            $fullPath = $dir . $name;
            imagesavealpha($img, false);
            imagepng($img, $fullPath, 9, PNG_ALL_FILTERS);
            imagedestroy($img);
            $this->losslessOptimizePngIfPossible($fullPath);
            $encryptedFile = EncryptedFile::create([
                'user_id' => Auth::guard('seed')->id() ?? null,
                'path'    => 'encrypted_files/'.$name,
                'size'    => $secretSize,
                'amount'  => $request->amount ?? 0,
                'is_paid' => $request->is_paid ?? 0,
            ]);
            $path = $encryptedFile->path;
            return response()->json(['path' => $path], 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
        }
    }
    public function decode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pictures.original' => 'required',
            'password' => 'nullable|min:6',
        ], [
            'pictures.original.required' => 'Image is required.',
        ]);
        if ($validator->fails()) {
            return response()->json([
                "message" => "false.",
                "success" => false,
                'errors'  => $validator->errors()
            ], 422);
        }
        try {
            $pictures = $request->get('pictures');
            $b64 = $pictures['original'] ?? '';
            $img = $this->loadBase64PngAsGdTruecolor($b64);
            if (!$img) {
                return response()->json([
                    'error' => 'Invalid image. Only PNG base64 is accepted.'
                ], 415)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $password = (string)($request->get('password') ?? '');
            $key = hash('sha256', $password, true);
            $iv  = "1234567812345678";
            $beginBits = $this->textBinASCII2('stego');
            $signBits  = $this->textBinASCII2('gravitation');
            $lenBegin = strlen($beginBits);
            $lenSign  = strlen($signBits);
            $x = 0; $y = 0; $ch = 0;
            $nextBit = function() use ($img, $w, $h, &$x, &$y, &$ch) {
                if ($x >= $w) return null;
                $rgb = imagecolorat($img, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                if ($ch === 0) $bit = (string)($r & 1);
                elseif ($ch === 1) $bit = (string)($g & 1);
                else $bit = (string)($b & 1);
                $ch++;
                if ($ch === 3) {
                    $ch = 0;
                    $y++;
                    if ($y === $h) { $y = 0; $x++; }
                }
                return $bit;
            };
            $window = '';
            $found = false;
            while (true) {
                $bit = $nextBit();
                if ($bit === null) break;
                $window .= $bit;
                if (strlen($window) > $lenBegin) $window = substr($window, -$lenBegin);
                if ($window === $beginBits) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                imagedestroy($img);
                return response()->json(["message"=>"No secret file found.", "error"=>"No secret file found."], 400);
            }
            $between = '';
            $window = '';
            $maxBetweenBits = 8192;
            while (true) {
                $bit = $nextBit();
                if ($bit === null) {
                    imagedestroy($img);
                    return response()->json(["message"=>"No secret file found.", "error"=>"Header not complete."], 400)
                        ->header('Access-Control-Allow-Origin', '*')
                        ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                        ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
                }
                $between .= $bit;
                $window .= $bit;
                if (strlen($window) > $lenSign) $window = substr($window, -$lenSign);
                if ($window === $signBits) {
                    $between = substr($between, 0, -$lenSign);
                    break;
                }
                if (strlen($between) > $maxBetweenBits) {
                    imagedestroy($img);
                    return response()->json(["message"=>"No secret file found.", "error"=>"Header not found."], 400)
                        ->header('Access-Control-Allow-Origin', '*')
                        ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                        ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
                }
            }
            $lengthData = $this->stringBinToStringChars8($between);
            if (!ctype_digit($lengthData)) {
                imagedestroy($img);
                return response()->json(["message"=>"No secret file found.", "error"=>"Invalid header length."], 400)
                    ->header('Access-Control-Allow-Origin', '*')
                    ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                    ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            $payloadBitsLen = (int)$lengthData;
            if ($payloadBitsLen <= 0) {
                imagedestroy($img);
                return response()->json(["message"=>"No secret file found.", "error"=>"Invalid payload length."], 400)
                    ->header('Access-Control-Allow-Origin', '*')
                    ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                    ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            $payloadBits = '';
            for ($i = 0; $i < $payloadBitsLen; $i++) {
                $bit = $nextBit();
                if ($bit === null) {
                    imagedestroy($img);
                    return response()->json(["message"=>"Corrupted image.", "error"=>"Payload incomplete."], 400)
                        ->header('Access-Control-Allow-Origin', '*')
                        ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                        ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
                }
                $payloadBits .= $bit;
            }
            imagedestroy($img);
            $cipherRaw = $this->bitsToBytes($payloadBits);
            $output = openssl_decrypt($cipherRaw, 'AES-256-CFB', $key, OPENSSL_RAW_DATA, $iv);
            if ($output === false) {
                return response()->json(["message"=>"Invalid password or corrupted data.", "error"=>"Invalid password or corrupted data."], 400)
                    ->header('Access-Control-Allow-Origin', '*')
                    ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                    ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            $sep = strpos($output, '|compressed|');
            $mimeType = $this->getMimeTypeFromBuffer($output);
            if($request->checkPassword && $mimeType == "application/octet-stream" && $sep == false){
                return response()->json(["password"=> true],200) 
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            if($mimeType == "application/octet-stream" && $sep == false){
                return response()->json([
                        "message"=> "invalid password, Valid password is required to decode file.",
                        "password"=> true,
                        'error'=>"Invalid password, Valid password is required to decode file."],
                        400);
            }
            if($request->checkPassword && $mimeType == "application/octet-stream" && $sep == false){
                return response()->json(["password"=> true],400)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            if ($sep === false) {
                return response()->json(["message"=>"No secret file found.", "error"=>"No secret file found."], 400)
                    ->header('Access-Control-Allow-Origin', '*')
                    ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                    ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            }
            $originalFileName = substr($output, 0, $sep);
            $fileContent = substr($output, $sep + 12);
            Storage::put('public/secret/' . $originalFileName, $fileContent);
            $downloadUrl = asset('storage/secret/' . $originalFileName);
            return response()->json([
                'message' => 'Secret file saved successfully.',
                'file'    => $downloadUrl,
                'name'    => $originalFileName
            ], 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
        }
    }

    private function loadBase64PngAsGdTruecolor(string $dataUriOrB64)
    {
        if (!preg_match('/^data:image\/png;base64,/', $dataUriOrB64)) {
            return null;
        }

        $b64 = preg_replace('/^data:image\/png;base64,/', '', $dataUriOrB64);
        $raw = base64_decode($b64);
        if ($raw === false) return null;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? finfo_buffer($finfo, $raw) : null;
        if ($finfo) finfo_close($finfo);

        if ($mime !== 'image/png') return null;

        $img = imagecreatefromstring($raw);
        if (!$img) return null;

        $w = imagesx($img); $h = imagesy($img);
        if (!imageistruecolor($img)) {
            $true = imagecreatetruecolor($w, $h);
            imagecopy($true, $img, 0, 0, 0, 0, $w, $h);
            imagedestroy($img);
            $img = $true;
        }

        return $img;
    }
    private function loadCoverAsGdTruecolor(string $path)
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['heic','heif'])) {
            if (!extension_loaded('imagick')) return null;

            $im = new \Imagick();
            $im->readImage($path);

            if (method_exists($im, 'setImageAlphaChannel')) {
                $im->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            }

            $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $im->setImageFormat('png');

            $blob = $im->getImageBlob();
            $im->clear();
            $im->destroy();

            $img = imagecreatefromstring($blob);
            if (!$img) return null;

            $w = imagesx($img); $h = imagesy($img);
            if (!imageistruecolor($img)) {
                $true = imagecreatetruecolor($w, $h);
                imagecopy($true, $img, 0, 0, 0, 0, $w, $h);
                imagedestroy($img);
                $img = $true;
            }
            return $img;
        }

        $mime = @mime_content_type($path);
        if (!$mime) return null;

        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            $img = @imagecreatefromjpeg($path);
        } elseif ($mime === 'image/png') {
            $img = @imagecreatefrompng($path);
        } else {
            $raw = @file_get_contents($path);
            $img = $raw ? @imagecreatefromstring($raw) : null;
        }

        if (!$img) return null;

        $w = imagesx($img); $h = imagesy($img);
        if (!imageistruecolor($img)) {
            $true = imagecreatetruecolor($w, $h);
            imagecopy($true, $img, 0, 0, 0, 0, $w, $h);
            imagedestroy($img);
            $img = $true;
        }

        return $img;
    }

    private function losslessOptimizePngIfPossible(string $fullPath): void
    {
        if (!extension_loaded('imagick')) return;

        try {
            $im = new \Imagick($fullPath);
            $im->stripImage();
            $im->setImageFormat('png');
            $im->setOption('png:compression-level', '9');
            $im->setOption('png:compression-filter', '9');
            $im->setOption('png:compression-strategy', '1');
            $im->setOption('png:exclude-chunks', 'all');
            $im->writeImage($fullPath);
            $im->clear();
            $im->destroy();
        } catch (\Throwable $e) {
        }
    }

    private function bytesToBits(string $bytes): string
    {
        $out = '';
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $out .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    private function bitsToBytes(string $bits): string
    {
        $out = '';
        $n = strlen($bits);
        for ($i = 0; $i + 7 < $n; $i += 8) {
            $out .= chr(bindec(substr($bits, $i, 8)));
        }
        return $out;
    }

    public function stringBinToStringChars8($strBin)
    {
        $arrayChars = str_split($strBin, 8);
        $result = '';
        for ($i = 0; $i < count($arrayChars); $i++) {
            $result .= $this->ASCIIBinText2($arrayChars[$i]);
        }
        return $result;
    }

    public function textBinASCII2($text)
    {
        $bin = [];
        for ($i = 0; $i < strlen($text); $i++) {
            $b = decbin(ord($text[$i]));
            $bin[] = str_pad($b, 8, '0', STR_PAD_LEFT);
        }
        return implode('', $bin);
    }

    public function ASCIIBinText2($bin)
    {
        return chr(bindec($bin));
    }
    private function saveBinaryDataToFile($output, $request)
    {
        $mimeType = $this->getMimeTypeFromBuffer($output);
        $extension = $this->mime2ext($mimeType);
        $filename = 'secretfile_' . uniqid() . '.'.$extension;
        $path = 'public/secret/' . $filename;
        Storage::put($path, $output);
    }

    private function getMimeTypeFromBuffer($buffer)
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        return $finfo->buffer($buffer);
    }

    private function mime2ext($mime)
    {
        $mime_to_ext = [
            'application/pdf' => 'pdf',
            'application/msword' => 'doc',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/zip' => 'zip',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'text/plain' => 'txt',
            'text/html' => 'html',
            'application/json' => 'json',
            'application/xml' => 'xml',
            'application/xhtml+xml' => 'xhtml',
            'text/xml'=>'xml',
            'text/csv'=>'csv',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp'=> 'webp',
            'image/bmp' => 'bmp',
            'image/tiff' => 'tiff',
            'image/x-icon' => 'ico',
            'image/svg+xml' => 'svg',
            'image/vnd.wap.wbmp' => 'wbmp',
            'image/vnd.microsoft.icon'=> 'ico',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            'audio/ogg' => 'ogg',
            'audio/aiff' => 'aiff',
            'audio/x-midi' => 'midi',
            'audio/x-wav' => 'wav',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
            'video/x-flv' => 'flv',
            'video/webm' => 'webm',
            'video/x-quicktime' => 'mov',
            'video/avi' => 'avi',
            'application/x-7z-compressed' => '7z',
            'application/x-rar-compressed' => 'rar',
            'application/x-tar' => 'tar',
            'application/gzip' => 'gz',
            'application/x-bzip2' => 'bz2',
            'application/x-cd-image' => 'iso',
            'application/bat' => 'bat',
            'application/vnd.android.package-archive' => 'apk',
            'application/x-msdownload' => 'exe',
            'application/x-font-ttf' => 'ttf',
            'application/x-font-otf' => 'otf',
            'application/x-pkcs12' => 'p12',
            'application/x-pkcs7-certificates' => 'p7b',
            'application/x-pkcs7-certreqresp' => 'p7r',
            'application/x-pkcs7-mime' => 'p7m',
            'application/x-pkcs7-signature' => 'p7s',
            'application/vnd.oasis.opendocument.text' => 'odt',
            'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
            'application/vnd.oasis.opendocument.presentation' => 'odp',
            'application/x-dvi' => 'dvi',
            'application/x-latex' => 'latex',
            'text/x-php' => 'php',
            'text/x-script.python' => 'py',
            'text/x-java-source' => 'java',
            'text/x-csrc' => 'c',
            'text/x-c++src' => 'cpp',
            'text/x-csharp' => 'cs',
            'text/x-htaccess' => 'htaccess',
            'text/x-markdown' => 'md',
            'text/css' => 'css',
        ];

        return $mime_to_ext[$mime] ?? 'txt';
    }
}
