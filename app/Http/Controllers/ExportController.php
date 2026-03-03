<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessFailedException;

class ExportController extends Controller
{
    // If ffmpeg isn't in PATH, set APP_FFMPEG=/usr/bin/ffmpeg (or full path) in .env
    protected function ffmpegPath(): string
    {
        return env('APP_FFMPEG', 'ffmpeg');
    }

    // **NEW FUNCTION** - Ensure dimensions are even numbers for libx264
    protected function makeEvenDimensions(int $width, int $height): array
    {
        // Make width even
        if ($width % 2 !== 0) {
            $width = $width + 1;
        }

        // Make height even  
        if ($height % 2 !== 0) {
            $height = $height + 1;
        }

        return ['width' => $width, 'height' => $height];
    }

    protected function processExport(Request $request, string $format)
    {
        $format = strtolower($format);
        $isGif = $format === 'gif';
        $formatLabel = $isGif ? 'GIF' : 'Video';
        // 1) Read payload
        $payload = $request->json()->all();

        // Validate bare minimum
        $canvasSize = data_get($payload, 'canvasSize');
        $bg        = data_get($payload, 'backgroundImage');
        $overlays  = data_get($payload, 'overlayImages', []);
        $effects   = data_get($payload, 'imageEffects', []);
        $canvasEffects = data_get($payload, 'canvasEffects', []);
        $settings  = data_get($payload, 'exportSettings', []);
        $durationMs = (int)($settings['duration'] ?? 4000);   // default 4s
        $aspectSetting = 'original';
        if (isset($settings['aspectRatio']) && is_string($settings['aspectRatio'])) {
            $aspectSetting = strtolower($settings['aspectRatio']);
        }
        $resolutionSetting = 'high';
        if (isset($settings['resolution']) && is_string($settings['resolution'])) {
            $resolutionSetting = strtolower($settings['resolution']);
        }
        $fps        = (int)($settings['fps'] ?? 30);  // Changed from 60 to 30
        if ($fps <= 0) {
            $fps = 30;
        }
        if ($isGif) {
            $fps = max(1, min($fps, 20));
        }

        if (!$canvasSize || !$bg) {
            return response()->json([
                'success' => false,
                'message' => 'Missing canvasSize or backgroundImage.'
            ], 422);
        }

        // Create a temp working dir
        $workId = 'export_' . Str::random(10);
        $workDir = storage_path("app/tmp/$workId");
        if (!is_dir($workDir)) {
            @mkdir($workDir, 0777, true);
        }

        try {
            // 2) Materialize assets (background + overlays + gif effects) to files
            $originalW = (int)$canvasSize['width'];
            $originalH = (int)$canvasSize['height'];

            // **FIX** - Make dimensions even for libx264 compatibility
            $evenDimensions = $this->makeEvenDimensions($originalW, $originalH);
            $w = $evenDimensions['width'];
            $h = $evenDimensions['height'];
            $cropX = 0;
            $cropY = 0;
            $cropWidth = $w;
            $cropHeight = $h;

            $parseAspectRatio = function (string $value): ?array {
                $parts = array_map('trim', explode(':', $value));
                if (count($parts) !== 2) {
                    return null;
                }
                $a = (float) $parts[0];
                $b = (float) $parts[1];
                if ($a <= 0 || $b <= 0) {
                    return null;
                }
                return [
                    'w' => $a,
                    'h' => $b,
                    'ratio' => $a / $b,
                ];
            };

            if ($aspectSetting !== 'original') {
                $aspectData = $parseAspectRatio($aspectSetting);
                if ($aspectData && $w > 0 && $h > 0) {
                    $desiredRatio = $aspectData['ratio'];
                    $currentRatio = $w / $h;
                    if ($desiredRatio > 0 && $currentRatio > 0) {
                        if ($desiredRatio > $currentRatio) {
                            $cropWidth = $w;
                            $cropHeight = (int) round($w / $desiredRatio);
                            $cropHeight = max(2, min($cropHeight, $h));
                            $cropY = (int) max(0, floor(($h - $cropHeight) / 2));
                            $cropX = 0;
                        } else {
                            $cropHeight = $h;
                            $cropWidth = (int) round($h * $desiredRatio);
                            $cropWidth = max(2, min($cropWidth, $w));
                            $cropX = (int) max(0, floor(($w - $cropWidth) / 2));
                            $cropY = 0;
                        }
                    }
                }
            }

            $cropWidth = max(2, min($cropWidth, $w));
            $cropHeight = max(2, min($cropHeight, $h));
            if ($cropX + $cropWidth > $w) {
                $cropX = max(0, $w - $cropWidth);
            }
            if ($cropY + $cropHeight > $h) {
                $cropY = max(0, $h - $cropHeight);
            }

            $scaleMap = [
                'low' => 0.5,
                'medium' => 0.75,
                'high' => 1.0,
            ];
            $scaleFactor = $scaleMap[$resolutionSetting] ?? 1.0;
            if (!is_numeric($scaleFactor) || $scaleFactor <= 0) {
                $scaleFactor = 1.0;
            }

            // Ensure mobile exports hit HD targets when high resolution is requested
            if ($resolutionSetting === 'high') {
                $longestEdge = max($cropWidth, $cropHeight);
                $targetLongestEdge = 1080;
                $requiredFactor = $targetLongestEdge / max(1, $longestEdge);

                if ($longestEdge > 0 && $longestEdge < $targetLongestEdge) {
                    $scaleFactor = max($scaleFactor, $requiredFactor);
                }

                $maxUpscaleFactor = 6.0;
                if ($scaleFactor > $maxUpscaleFactor && $requiredFactor <= $maxUpscaleFactor) {
                    $scaleFactor = $maxUpscaleFactor;
                }
            }

            $outputWidth = (int) round($cropWidth * $scaleFactor);
            $outputHeight = (int) round($cropHeight * $scaleFactor);
            if ($outputWidth < 2) {
                $outputWidth = $cropWidth;
            }
            if ($outputHeight < 2) {
                $outputHeight = $cropHeight;
            }
            $outputEven = $this->makeEvenDimensions($outputWidth, $outputHeight);
            $outputWidth = max(2, $outputEven['width']);
            $outputHeight = max(2, $outputEven['height']);

            // Background
            $bgPath = $workDir . '/bg.png';

            // Check if background file exists before running ffmpeg
            try {
                $this->storeImageLike($bg, $bgPath, $w, $h);
            } catch (\Throwable $bgEx) {
                // Check if the error is due to ffmpeg not found or path issue
                $ffmpegPath = $this->ffmpegPath();
                $ffmpegExists = false;
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    // Windows: check if file exists or in PATH
                    if (file_exists($ffmpegPath) || shell_exec("where $ffmpegPath")) {
                        $ffmpegExists = true;
                    }
                } else {
                    // Unix: check if file exists or in PATH
                    if (file_exists($ffmpegPath) || shell_exec("which $ffmpegPath")) {
                        $ffmpegExists = true;
                    }
                }

                if (!$ffmpegExists) {
                    $errorMsg = "FFmpeg binary not found at path: '$ffmpegPath'. Please set APP_FFMPEG in your .env to the correct ffmpeg binary location.";
                } else {
                    $errorMsg = $bgEx->getMessage();
                }

                // Cleanup
                $this->cleanupDir($workDir);

                return response()->json([
                    'success' => false,
                    'message' => "{$formatLabel} export failed",
                    'error'   => $errorMsg,
                ], 500);
            }

            // Static overlay images (PNGs/JPGs)
            $overlayInputs = []; // list of ['path'=>..., 'x'=>..., 'y'=>..., 'w'=>..., 'h'=>..., 'rotation'=>...]
            foreach ($overlays as $ov) {
                // We only need drawable data; skip locked/base image (id 0) etc.
                $media = $ov['media'] ?? null;
                if (!$media) continue;

                $src  = $media['preview'] ?? null;  // may be data URL or http(s)
                if (!$src) continue;

                $path = $workDir . '/ov_' . $ov['id'] . '.png';
                $this->fetchToImage($src, $path);

                // Respect client-side zoom (crop) before scaling to canvas size
                $zoom = $ov['zoom'] ?? null;
                if (is_array($zoom)) {
                    $scale = isset($zoom['scale']) ? (float) $zoom['scale'] : 1.0;
                    $offsetX = isset($zoom['offsetX']) ? (float) $zoom['offsetX'] : 0.0;
                    $offsetY = isset($zoom['offsetY']) ? (float) $zoom['offsetY'] : 0.0;

                    $needsCrop = ($scale > 1.001) || (abs($offsetX) > 0.01) || (abs($offsetY) > 0.01);
                    if ($needsCrop) {
                        $imageInfo = @getimagesize($path);
                        if ($imageInfo && $imageInfo[0] > 0 && $imageInfo[1] > 0) {
                            $sourceWidth = (float) $imageInfo[0];
                            $sourceHeight = (float) $imageInfo[1];

                            $cropWidth = $sourceWidth / max(1.0, $scale);
                            $cropHeight = $sourceHeight / max(1.0, $scale);

                            $centeredX = ($sourceWidth - $cropWidth) / 2.0 + $offsetX;
                            $centeredY = ($sourceHeight - $cropHeight) / 2.0 + $offsetY;

                            $cropX = max(0.0, min($sourceWidth - $cropWidth, $centeredX));
                            $cropY = max(0.0, min($sourceHeight - $cropHeight, $centeredY));

                            $cropWidth = max(1, (int) round($cropWidth));
                            $cropHeight = max(1, (int) round($cropHeight));
                            $cropX = max(0, min((int) round($cropX), (int) ($sourceWidth - $cropWidth)));
                            $cropY = max(0, min((int) round($cropY), (int) ($sourceHeight - $cropHeight)));

                            if ($cropWidth > 0 && $cropHeight > 0) {
                                $cropPath = $workDir . '/ov_' . $ov['id'] . '_crop.png';
                                $cropFilter = sprintf(
                                    'crop=%d:%d:%d:%d,format=rgba',
                                    $cropWidth,
                                    $cropHeight,
                                    $cropX,
                                    $cropY
                                );

                                $ffmpeg = $this->ffmpegPath();
                                $cropCmd = $ffmpeg . ' -y -i ' . escapeshellarg($path) . ' -vf ' . escapeshellarg($cropFilter) . ' ' . escapeshellarg($cropPath);

                                $cropProcess = Process::fromShellCommandline($cropCmd);
                                $cropProcess->setTimeout(30);
                                $cropProcess->run();

                                if ($cropProcess->isSuccessful()) {
                                    @unlink($path);
                                    $path = $cropPath;
                                } else {
                                    Log::warning('Failed to apply zoom crop during export.', [
                                        'image_id' => $ov['id'] ?? null,
                                        'error' => $cropProcess->getErrorOutput(),
                                    ]);
                                }
                            }
                        }
                    }
                }

                $overlayInputs[] = [
                    'path' => $path,
                    'x'    => (int)($ov['position']['x'] ?? 0),
                    'y'    => (int)($ov['position']['y'] ?? 0),
                    'w'    => (int)($ov['dimensions']['width'] ?? 0),
                    'h'    => (int)($ov['dimensions']['height'] ?? 0),
                    'rotation' => (float)($ov['rotation'] ?? 0),
                ];
            }

            // Static aur animated effects ko alag handle karo
            $gifInputs = [];    // animated GIFs
            $staticInputs = []; // static effects (PNG/JPG)

            foreach ($effects as $ef) {
                $url = $ef['effectUrl'] ?? null;
                if (!$url) continue;
                $sourcePath = $ef['sourcePath'] ?? null;
                $primarySource = $sourcePath ?: $url;

                $isAnimated = $this->isAnimatedEffect($url);

                $targetX = (float) data_get($ef, 'targetPosition.x', 0);
                $targetY = (float) data_get($ef, 'targetPosition.y', 0);
                $targetWidth = (float) data_get($ef, 'targetDimensions.width', 0);
                $targetHeight = (float) data_get($ef, 'targetDimensions.height', 0);

                $relativeX = (float) data_get($ef, 'relativeX', 0);
                $relativeY = (float) data_get($ef, 'relativeY', 0);
                $relativeWidth = (float) data_get($ef, 'relativeWidth', 0);
                $relativeHeight = (float) data_get($ef, 'relativeHeight', 0);

                $canvasRect = data_get($ef, 'canvasRect', []);

                $canvasX = data_get($canvasRect, 'x');
                if ($canvasX === null) {
                    $canvasX = data_get($ef, 'canvasX');
                }
                if ($canvasX === null) {
                    $canvasX = data_get($ef, 'effectPosition.x');
                }
                if ($canvasX === null) {
                    $canvasX = $targetX + $relativeX * $targetWidth;
                }

                $canvasY = data_get($canvasRect, 'y');
                if ($canvasY === null) {
                    $canvasY = data_get($ef, 'canvasY');
                }
                if ($canvasY === null) {
                    $canvasY = data_get($ef, 'effectPosition.y');
                }
                if ($canvasY === null) {
                    $canvasY = $targetY + $relativeY * $targetHeight;
                }

                $canvasWidth = data_get($canvasRect, 'width');
                if ($canvasWidth === null) {
                    $canvasWidth = data_get($ef, 'canvasWidth');
                }
                if ($canvasWidth === null) {
                    $canvasWidth = data_get($ef, 'effectDimensions.width');
                }
                if ($canvasWidth === null) {
                    $canvasWidth = data_get($ef, 'visibleArea.width');
                }
                if ($canvasWidth === null) {
                    $canvasWidth = $relativeWidth * $targetWidth;
                }

                $canvasHeight = data_get($canvasRect, 'height');
                if ($canvasHeight === null) {
                    $canvasHeight = data_get($ef, 'canvasHeight');
                }
                if ($canvasHeight === null) {
                    $canvasHeight = data_get($ef, 'effectDimensions.height');
                }
                if ($canvasHeight === null) {
                    $canvasHeight = data_get($ef, 'visibleArea.height');
                }
                if ($canvasHeight === null) {
                    $canvasHeight = $relativeHeight * $targetHeight;
                }

                $opacity = (float)($ef['opacity'] ?? 0.45);

                $x = (float) $canvasX;
                $y = (float) $canvasY;
                $wEf = max(1.0, (float) $canvasWidth);
                $hEf = max(1.0, (float) $canvasHeight);

                if ($isAnimated) {
                    // Handle as animated GIF
                    $gifPath = $workDir . '/ef_' . md5($url) . '.gif';
                    $this->fetchToFile($primarySource, $gifPath, $url);

                    $gifInputs[] = [
                        'path'   => $gifPath,
                        'x'      => $x,
                        'y'      => $y,
                        'w'      => $wEf,
                        'h'      => $hEf,
                        'opacity' => $opacity
                    ];
                } else {
                    // Handle as static image
                    $staticPath = $workDir . '/ef_static_' . md5($url) . '.png';
                    $this->fetchToImage($primarySource, $staticPath, $url);

                    $staticInputs[] = [
                        'path'   => $staticPath,
                        'x'      => $x,
                        'y'      => $y,
                        'w'      => $wEf,
                        'h'      => $hEf,
                        'opacity' => $opacity
                    ];
                }
            }

            // Canvas-level overlays (animation overlays rendered above everything)
            foreach ($canvasEffects as $ce) {
                $url = $ce['gifUrl'] ?? null;
                if (!$url) continue;
                $sourcePath = $ce['sourcePath'] ?? null;
                $primarySource = $sourcePath ?: $url;

                $isAnimated = $this->isAnimatedEffect($url);
                $x = (int) data_get($ce, 'position.x', 0);
                $y = (int) data_get($ce, 'position.y', 0);
                $wCe = (int) data_get($ce, 'dimensions.width', 0);
                $hCe = (int) data_get($ce, 'dimensions.height', 0);
                $opacity = (float) ($ce['opacity'] ?? 1.0);

                if ($isAnimated) {
                    $gifPath = $workDir . '/canvas_' . md5($url) . '.gif';
                    $this->fetchToFile($primarySource, $gifPath, $url);

                    $gifInputs[] = [
                        'path'    => $gifPath,
                        'x'       => $x,
                        'y'       => $y,
                        'w'       => $wCe,
                        'h'       => $hCe,
                        'opacity' => $opacity,
                        'is_canvas_overlay' => true,
                    ];
                } else {
                    $staticPath = $workDir . '/canvas_static_' . md5($url) . '.png';
                    $this->fetchToImage($primarySource, $staticPath, $url);

                    $staticInputs[] = [
                        'path'    => $staticPath,
                        'x'       => $x,
                        'y'       => $y,
                        'w'       => $wCe,
                        'h'       => $hCe,
                        'opacity' => $opacity,
                        'is_canvas_overlay' => true,
                    ];
                }
            }

            // 3) Build ffmpeg command
            $baseOutput = $workDir . '/out.mp4';
            $tSec = max(1, $durationMs / 1000.0);

            $inputs = [];
            $filter = [];

            // Input 0: background
            $inputs[] = "-loop 1 -t {$tSec} -i " . escapeshellarg($bgPath);
            $vLabel = '[v0]';

            // **IMPROVED** - Scale bg to even dimensions & set format+sar  
            $filter[] = "[0:v]scale={$w}:{$h}:force_original_aspect_ratio=disable,format=rgba,setsar=1{$vLabel}";

            $idx = 1;

            // Static overlays
            foreach ($overlayInputs as $ov) {
                $inputs[] = "-i " . escapeshellarg($ov['path']);
                $labelIn = "[$idx:v]";

                // scale overlay to its target w/h (if provided), keep rgba
                $ow = $ov['w'] > 0 ? $ov['w'] : 'iw';
                $oh = $ov['h'] > 0 ? $ov['h'] : 'ih';

                $scaled = "[ov{$idx}]";
                $filter[] = "{$labelIn}scale={$ow}:{$oh}:flags=lanczos,setsar=1,format=rgba{$scaled}";

                // rotation (if any) about center
                $rotOut = $scaled;
                if (!empty($ov['rotation'])) {
                    $a = (float)$ov['rotation'] * M_PI / 180.0;
                    $rotLbl = "[ovr{$idx}]";
                    // rotate keeps full frame; then overlay at x,y
                    $filter[] = "{$scaled}rotate={$a}:c=0x00000000:ow=rotw(iw):oh=roth(ih){$rotLbl}";
                    $rotOut = $rotLbl;
                }

                $outLbl = "[v{$idx}]";
                $x = (int)$ov['x'];
                $y = (int)$ov['y'];

                $filter[] = "{$vLabel}{$rotOut}overlay=x={$x}:y={$y}{$outLbl}";
                $vLabel = $outLbl;
                $idx++;
            }

            // Static effects ko simple overlay ki tarah add karo
            foreach ($staticInputs as $s) {
                $inputs[] = "-i " . escapeshellarg($s['path']);
                $labelIn = "[$idx:v]";

                // scale static effect
                $ow = $s['w'] > 0 ? max(1, (int) round($s['w'])) : 'iw';
                $oh = $s['h'] > 0 ? max(1, (int) round($s['h'])) : 'ih';
                $scaled = "[st{$idx}]";
                if ($ow !== 'iw' && $oh !== 'ih') {
                    $scaleSteps = [
                        "scale={$ow}:{$oh}:flags=lanczos:force_original_aspect_ratio=increase",
                        "crop={$ow}:{$oh}",
                        "format=rgba",
                        "setsar=1"
                    ];
                    $filter[] = "{$labelIn}" . implode(',', $scaleSteps) . "{$scaled}";
                } else {
                    $filter[] = "{$labelIn}scale=iw:ih,format=rgba,setsar=1{$scaled}";
                }

                // Opacity
                $opacity = max(0.0, min(1.0, $s['opacity']));
                $alphaLbl = $scaled;
                if ($opacity < 1.0) {
                    $alphaOut = "[sta{$idx}]";
                    $filter[] = "{$scaled}lutrgb=a=val*{$opacity}{$alphaOut}";
                    $alphaLbl = $alphaOut;
                }

                $outLbl = "[v{$idx}]";
                $x = (int) round($s['x']);
                $y = (int) round($s['y']);

                $filter[] = "{$vLabel}{$alphaLbl}overlay=x={$x}:y={$y}{$outLbl}";
                $vLabel = $outLbl;
                $idx++;
            }

            // Animated GIFs ko stream_loop ke sath handle karo
            foreach ($gifInputs as $g) {
                $inputs[] = "-stream_loop -1 -i " . escapeshellarg($g['path']);
                $labelIn = "[$idx:v]";

                // Normalize fps & scale
                $scaled = "[gif{$idx}]";
                $ow = $g['w'] > 0 ? max(1, (int) round($g['w'])) : 'iw';
                $oh = $g['h'] > 0 ? max(1, (int) round($g['h'])) : 'ih';
                if ($ow !== 'iw' && $oh !== 'ih') {
                    $scaleSteps = [
                        "fps={$fps}",
                        "scale={$ow}:{$oh}:flags=lanczos:force_original_aspect_ratio=increase",
                        "crop={$ow}:{$oh}",
                        "format=rgba",
                        "setsar=1"
                    ];
                    $filter[] = "{$labelIn}" . implode(',', $scaleSteps) . "{$scaled}";
                } else {
                    $filter[] = "{$labelIn}fps={$fps},scale=iw:ih,format=rgba,setsar=1{$scaled}";
                }

                // Opacity
                $opacity = max(0.0, min(1.0, $g['opacity']));
                $alphaLbl = $scaled;
                if ($opacity < 1.0) {
                    $alphaOut = "[gifa{$idx}]";
                    $filter[] = "{$scaled}lutrgb=a=val*{$opacity}{$alphaOut}";
                    $alphaLbl = $alphaOut;
                }

                $outLbl = "[v{$idx}]";
                $x = (int) round($g['x']);
                $y = (int) round($g['y']);

                // shortest=1 ensures we don't extend beyond bg duration
                $filter[] = "{$vLabel}{$alphaLbl}overlay=x={$x}:y={$y}:shortest=1:enable='between(t,0,{$tSec})'{$outLbl}";
                $vLabel = $outLbl;
                $idx++;
            }

            $finalLabel = $vLabel;
            $applyCrop = ($cropWidth !== $w) || ($cropHeight !== $h) || $cropX !== 0 || $cropY !== 0;
            if ($applyCrop) {
                $filter[] = "{$finalLabel}crop={$cropWidth}:{$cropHeight}:{$cropX}:{$cropY}[vcrop]";
                $finalLabel = '[vcrop]';
            }

            $needsScale = ($outputWidth !== $cropWidth) || ($outputHeight !== $cropHeight);
            if ($needsScale) {
                $filter[] = "{$finalLabel}scale={$outputWidth}:{$outputHeight}:flags=lanczos,setsar=1[vfinal]";
                $finalLabel = '[vfinal]';
            } else {
                $filter[] = "{$finalLabel}setsar=1[vfinal]";
                $finalLabel = '[vfinal]';
            }

            $filterGraph = implode(';', $filter);
            $mapLabel = trim($finalLabel, '[]');

            // Balanced for HD quality + faster turnaround, especially for mobile exports
            $cmd = $this->ffmpegPath() . " -y "
                . implode(' ', $inputs)
                . " -filter_complex " . escapeshellarg($filterGraph)
                . " -map [{$mapLabel}] -c:v libx264 -crf 20 -preset veryfast -pix_fmt yuv420p -movflags +faststart -r {$fps} -t {$tSec} "
                . escapeshellarg($baseOutput);

            // 4) Run ffmpeg
            $process = Process::fromShellCommandline($cmd);
            $process->setTimeout(120);
            $process->run();

            if (!$process->isSuccessful()) {
                // Try to get more info from process error output
                $errorOutput = $process->getErrorOutput();
                $outputText = $process->getOutput();

                // Check for common issues and provide helpful messages
                if (
                    strpos($errorOutput, 'height not divisible by 2') !== false ||
                    strpos($errorOutput, 'width not divisible by 2') !== false
                ) {
                    $errorMsg = "Video dimensions must be even numbers for H.264 encoding. Original: {$originalW}x{$originalH}, Adjusted: {$outputWidth}x{$outputHeight}. This should have been automatically fixed - please try again.";
                } else if (strpos($errorOutput, 'No such file or directory') !== false) {
                    $errorMsg = "One or more input files could not be found or processed. Please check that all images are valid.";
                } else {
                    $errorMsg = "FFmpeg encoding failed.\n\nCommand: {$cmd}\n\nError: {$errorOutput}";
                }

                // Cleanup
                $this->cleanupDir($workDir);

                return response()->json([
                    'success' => false,
                    'message' => "{$formatLabel} export failed",
                    'error'   => $errorMsg,
                ], 500);
            }

            // Check if output file was actually created and has content
            if (!file_exists($baseOutput) || filesize($baseOutput) === 0) {
                $this->cleanupDir($workDir);
                return response()->json([
                    'success' => false,
                    'message' => "{$formatLabel} export failed",
                    'error' => "Output {$format} file was not created or is empty.",
                ], 500);
            }

            if ($isGif) {
                $palettePath = $workDir . '/palette.png';
                $gifOutput = $workDir . '/out.gif';

                $paletteCmd = $this->ffmpegPath() . " -y -i " . escapeshellarg($baseOutput)
                    . " -vf " . escapeshellarg("fps={$fps},scale={$outputWidth}:{$outputHeight}:flags=lanczos,palettegen")
                    . " " . escapeshellarg($palettePath);
                $paletteProcess = Process::fromShellCommandline($paletteCmd);
                $paletteProcess->setTimeout(60);
                $paletteProcess->run();

                if (!$paletteProcess->isSuccessful()) {
                    $errorOutput = $paletteProcess->getErrorOutput();
                    $this->cleanupDir($workDir);
                    return response()->json([
                        'success' => false,
                        'message' => "{$formatLabel} export failed",
                        'error'   => "Palette generation failed. {$errorOutput}",
                    ], 500);
                }

                $gifCmd = $this->ffmpegPath() . " -y -i " . escapeshellarg($baseOutput)
                    . " -i " . escapeshellarg($palettePath)
                    . " -lavfi " . escapeshellarg("fps={$fps},scale={$outputWidth}:{$outputHeight}:flags=lanczos[x];[x][1:v]paletteuse=dither=bayer")
                    . " " . escapeshellarg($gifOutput);
                $gifProcess = Process::fromShellCommandline($gifCmd);
                $gifProcess->setTimeout(120);
                $gifProcess->run();

                if (!$gifProcess->isSuccessful()) {
                    $errorOutput = $gifProcess->getErrorOutput();
                    $this->cleanupDir($workDir);
                    return response()->json([
                        'success' => false,
                        'message' => "{$formatLabel} export failed",
                        'error'   => "GIF encoding failed. {$errorOutput}",
                    ], 500);
                }

                if (!file_exists($gifOutput) || filesize($gifOutput) === 0) {
                    $this->cleanupDir($workDir);
                    return response()->json([
                        'success' => false,
                        'message' => "{$formatLabel} export failed",
                        'error' => 'Output GIF file was not created or is empty.',
                    ], 500);
                }

                @unlink($palettePath);
                @unlink($baseOutput);

                $filename = 'cinemaglow-' . time() . '.gif';
                return response()->download($gifOutput, $filename, [
                    'Content-Type' => 'image/gif'
                ])->deleteFileAfterSend(true);
            }

            // 5) Stream the MP4 back
            $filename = 'cinemaglow-' . time() . '.mp4';
            return response()->download($baseOutput, $filename, [
                'Content-Type' => 'video/mp4'
            ])->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            // Cleanup
            $this->cleanupDir($workDir);

            // Try to provide more context if the error is related to ffmpeg or file not found
            $errorMsg = $e->getMessage();
            if (strpos($errorMsg, 'ffmpeg') !== false || strpos($errorMsg, 'not found') !== false || strpos($errorMsg, 'No such file or directory') !== false) {
                $ffmpegPath = $this->ffmpegPath();
                $ffmpegExists = false;
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    if (file_exists($ffmpegPath) || shell_exec("where $ffmpegPath")) {
                        $ffmpegExists = true;
                    }
                } else {
                    if (file_exists($ffmpegPath) || shell_exec("which $ffmpegPath")) {
                        $ffmpegExists = true;
                    }
                }
                if (!$ffmpegExists) {
                    $errorMsg = "FFmpeg binary not found at path: '$ffmpegPath'. Please set APP_FFMPEG in your .env to the correct ffmpeg binary location.";
                }
            }

            return response()->json([
                'success' => false,
                'message' => "{$formatLabel} export failed",
                'error'   => $errorMsg,
            ], 500);
        }
    }

    public function exportVideo(Request $request)
    {
        return $this->processExport($request, 'video');
    }

    public function exportGif(Request $request)
    {
        return $this->processExport($request, 'gif');
    }

    // Check karta hai ke effect animated hai ya static
    protected function isAnimatedEffect(string $url): bool
    {
        // Check URL extension or content
        if (str_contains($url, '.gif') || str_contains($url, 'giphy.com')) {
            return true;
        }

        // For data URLs, check mime type
        if (str_starts_with($url, 'data:')) {
            return str_contains($url, 'data:image/gif');
        }

        return false;
    }

    protected function storeImageLike(array $bg, string $destPng, int $w, int $h): void
    {
        $media = $bg['media'] ?? null;
        if (!$media) throw new \RuntimeException('Background media missing.');

        $src = $media['preview'] ?? null; // can be data URL or http(s)
        if (!$src) throw new \RuntimeException('Background media preview missing.');

        // Fetch to temp raw file
        $tmp = dirname($destPng) . '/__bg_src_' . Str::random(6);
        $this->fetchToFile($src, $tmp);

        // **IMPROVED** - Use better scaling with force_original_aspect_ratio
        $ff = $this->ffmpegPath();
        $cmd = "$ff -y -i " . escapeshellarg($tmp) . " -vf " . escapeshellarg("scale={$w}:{$h}:force_original_aspect_ratio=disable,format=rgba,setsar=1") . " -frames:v 1 " . escapeshellarg($destPng);
        $p = Process::fromShellCommandline($cmd);
        $p->setTimeout(30);
        $p->run();
        @unlink($tmp);

        if (!$p->isSuccessful()) {
            throw new ProcessFailedException($p);
        }
    }

    protected function fetchToImage(string $src, string $destPng, ?string $fallbackUrl = null): void
    {
        $tmp = dirname($destPng) . '/__img_' . Str::random(6);
        $this->fetchToFile($src, $tmp, $fallbackUrl);

        // Convert to PNG while forcing an RGBA pixel format so transparency is preserved
        $ff = $this->ffmpegPath();
        $cmd = "$ff -y -i " . escapeshellarg($tmp) . " -vf " . escapeshellarg("format=rgba") . " -frames:v 1 " . escapeshellarg($destPng);
        $p = Process::fromShellCommandline($cmd);
        $p->setTimeout(30);
        $p->run();
        @unlink($tmp);

        if (!$p->isSuccessful()) {
            throw new ProcessFailedException($p);
        }
    }

    protected function fetchToFile(string $src, string $dest, ?string $fallbackUrl = null): void
    {
        if ($this->tryFetchSource($src, $dest)) {
            return;
        }

        if ($fallbackUrl && $fallbackUrl !== $src) {
            if ($this->tryFetchSource($fallbackUrl, $dest)) {
                return;
            }
        }

        throw new \RuntimeException('Failed to fetch remote file: ' . ($fallbackUrl ?? $src));
    }

    protected function tryFetchSource(?string $src, string $dest): bool
    {
        if (!$src) {
            return false;
        }

        if ($local = $this->resolveLocalSource($src)) {
            if (!@copy($local, $dest)) {
                throw new \RuntimeException('Failed to copy local file: ' . $local);
            }
            return true;
        }

        if (str_starts_with($src, 'data:')) {
            if (!preg_match('#^data:(.*?);base64,(.*)$#', $src, $m)) {
                throw new \RuntimeException('Invalid data URL.');
            }
            $raw = base64_decode($m[2]);
            if ($raw === false) {
                throw new \RuntimeException('Failed to decode base64 data.');
            }
            file_put_contents($dest, $raw);
            return true;
        }

        if (preg_match('#^https?://#i', $src)) {
            $ctx = stream_context_create([
                'http' => ['timeout' => 20],
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $raw = @file_get_contents($src, false, $ctx);
            if ($raw === false) {
                return false;
            }
            file_put_contents($dest, $raw);
            return true;
        }

        if (file_exists($src)) {
            if (!@copy($src, $dest)) {
                throw new \RuntimeException('Failed to copy file: ' . $src);
            }
            return true;
        }

        return false;
    }

    protected function resolveLocalSource(string $src): ?string
    {
        $trimmed = trim($src);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'data:')) {
            return null;
        }

        $schemeMatch = preg_match('#^[a-z][a-z0-9+\-.]*://#i', $trimmed);
        if ($schemeMatch) {
            $parsed = parse_url($trimmed);
            if (!$parsed || empty($parsed['path'])) {
                return null;
            }

            $host = strtolower($parsed['host'] ?? '');
            $path = ltrim($parsed['path'], '/');

            $allowedHosts = [];
            if ($appUrl = config('app.url')) {
                $appParsed = @parse_url($appUrl);
                if ($appParsed && !empty($appParsed['host'])) {
                    $allowedHosts[] = strtolower($appParsed['host']);
                }
            }

            if (function_exists('request')) {
                $requestHost = request()?->getHost();
                if ($requestHost) {
                    $allowedHosts[] = strtolower($requestHost);
                }
            }

            $allowedHosts[] = '127.0.0.1';
            $allowedHosts[] = 'localhost';
            $allowedHosts = array_filter(array_unique($allowedHosts));

            if (!in_array($host, $allowedHosts, true)) {
                return null;
            }

            $trimmed = $path;
        }

        if (file_exists($trimmed)) {
            return realpath($trimmed) ?: $trimmed;
        }

        $normalized = ltrim($trimmed, '/');
        $candidates = [];

        if (str_starts_with($normalized, 'storage/')) {
            $relative = substr($normalized, strlen('storage/'));
            $candidates[] = public_path($normalized);
            $candidates[] = public_path('storage/' . $relative);
            $candidates[] = storage_path('app/public/' . $relative);
        }

        $candidates[] = public_path($normalized);
        $candidates[] = storage_path('app/public/' . $normalized);
        $candidates[] = base_path($normalized);
        $candidates[] = base_path($trimmed);

        foreach ($candidates as $candidate) {
            if ($candidate && file_exists($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }

        return null;
    }

    protected function cleanupDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        $files = new \RecursiveIteratorIterator($it, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getRealPath()) : @unlink($file->getRealPath());
        }
        @rmdir($dir);
    }
}
