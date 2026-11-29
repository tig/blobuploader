<?php
/**
 * Standalone check that EXIF Orientation is applied before JPEG re-encode.
 *
 * Phone portraits are often stored as landscape pixels with Orientation 6
 * or 8. handleImageProcessing() resizes with thumbnailImage() and writes a
 * new JPEG, which drops EXIF. Without auto-orient first, the stored pixels
 * stay sideways.
 *
 * Run: php tig/blobuploader/tests/exif_orientation_test.php
 */

require __DIR__ . '/../helpers/ImageProcessor.php';

use tig\blobuploader\helpers\ImageProcessor;

function assert_true($condition, $message)
{
	if (!$condition) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
	echo "ok: $message\n";
}

function jpeg_with_exif_orientation($jpegBytes, $orientation)
{
	if (substr($jpegBytes, 0, 2) !== "\xFF\xD8") {
		fwrite(STDERR, "FAIL: generated image is not a JPEG\n");
		exit(1);
	}

	$app1 =
		"\xFF\xE1" .
		pack('n', 34) .
		"Exif\x00\x00" .
		"II*\x00" .
		pack('V', 8) .
		pack('v', 1) .
		pack('v', 0x0112) .
		pack('v', 3) .
		pack('V', 1) .
		pack('V', $orientation) .
		pack('V', 0);

	return "\xFF\xD8" . $app1 . substr($jpegBytes, 2);
}

function make_landscape_jpeg_bytes()
{
	$img = new Imagick();
	$img->newImage(400, 200, new ImagickPixel('#cc0000'));
	$draw = new ImagickDraw();
	$draw->setFillColor(new ImagickPixel('#0000cc'));
	$draw->rectangle(200, 0, 399, 199);
	$img->drawImage($draw);
	$img->setImageFormat('jpeg');
	$img->setImageCompressionQuality(90);
	$blob = $img->getImageBlob();
	$img->clear();
	return $blob;
}

function pixel_is_red(Imagick $image, $x, $y)
{
	$color = $image->getImagePixelColor($x, $y)->getColor();
	return $color['r'] > 150 && $color['b'] < 80;
}

function pixel_is_blue(Imagick $image, $x, $y)
{
	$color = $image->getImagePixelColor($x, $y)->getColor();
	return $color['b'] > 150 && $color['r'] < 80;
}

function leftover_orientation_is_safe(Imagick $image)
{
	$orientation = (int) $image->getImageOrientation();
	return $orientation === 0 || $orientation === Imagick::ORIENTATION_TOPLEFT;
}

if (!extension_loaded('imagick')) {
	fwrite(STDERR, "SKIP: Imagick extension is not loaded.\n");
	exit(0);
}

$controller = file_get_contents(__DIR__ . '/../controller/blobuploader.php');
assert_true($controller !== false, 'loaded blobuploader.php');
assert_true(
	preg_match(
		'/readImage\(\$file_to_upload\[\'tmp_name\'\]\);\s+\$this->imageProcessor->applyExifOrientation\(\$imagick\);/',
		$controller
	) === 1,
	'processSingleFileLocal applies EXIF orientation immediately after readImage'
);

$processorSource = file_get_contents(__DIR__ . '/../helpers/ImageProcessor.php');
assert_true(
	strpos($processorSource, "method_exists(\$imagick, 'autoOrient')") !== false,
	'applyExifOrientation prefers autoOrient when the method exists'
);
assert_true(
	strpos($processorSource, 'getImageOrientation()') !== false,
	'applyExifOrientation falls back to getImageOrientation'
);

$workDir = sys_get_temp_dir() . '/blobuploader-orient-' . getmypid();
if (!mkdir($workDir, 0777, true) && !is_dir($workDir)) {
	fwrite(STDERR, "FAIL: could not create $workDir\n");
	exit(1);
}

$plainBytes = make_landscape_jpeg_bytes();
$cases = [
	'orient6' => [
		'bytes' => jpeg_with_exif_orientation($plainBytes, Imagick::ORIENTATION_RIGHTTOP),
		'sourceOrientation' => Imagick::ORIENTATION_RIGHTTOP,
		'original' => [1080, 2160],
		'sized' => [384, 768],
		'check' => function (Imagick $image, $width, $height) {
			$midX = (int) ($width / 2);
			return pixel_is_red($image, $midX, 10) && pixel_is_blue($image, $midX, $height - 10);
		},
		'pixels' => 'red on top, blue on the bottom (90 CW)',
	],
	'orient8' => [
		'bytes' => jpeg_with_exif_orientation($plainBytes, Imagick::ORIENTATION_LEFTBOTTOM),
		'sourceOrientation' => Imagick::ORIENTATION_LEFTBOTTOM,
		'original' => [1080, 2160],
		'sized' => [384, 768],
		'check' => function (Imagick $image, $width, $height) {
			$midX = (int) ($width / 2);
			return pixel_is_blue($image, $midX, 10) && pixel_is_red($image, $midX, $height - 10);
		},
		'pixels' => 'blue on top, red on the bottom (90 CCW)',
	],
	'upright' => [
		'bytes' => $plainBytes,
		'sourceOrientation' => 0,
		'original' => [3840, 1920],
		'sized' => [1024, 512],
		'check' => function (Imagick $image, $width, $height) {
			$midY = (int) ($height / 2);
			return pixel_is_red($image, 10, $midY) && pixel_is_blue($image, $width - 10, $midY);
		},
		'pixels' => 'red on the left, blue on the right',
	],
];

$sizes = [
	'original' => [3840, 2160],
	'sized' => [1024, 768],
	'thumbnail' => [300, 300],
];

$processor = new ImageProcessor();

try {
	foreach ($cases as $name => $case) {
		$sourcePath = $workDir . '/' . $name . '_source.jpg';
		file_put_contents($sourcePath, $case['bytes']);

		$imagick = new Imagick($sourcePath);
		$sourceGeo = $imagick->getImageGeometry();
		assert_true(
			(int) $sourceGeo['width'] === 400 && (int) $sourceGeo['height'] === 200,
			"$name source pixels are 400x200 landscape"
		);
		assert_true(
			(int) $imagick->getImageOrientation() === $case['sourceOrientation'],
			"$name source Orientation is {$case['sourceOrientation']}"
		);

		$processor->applyExifOrientation($imagick);
		$results = $processor->handleImageProcessing($imagick, $sizes, $workDir, $name, 'jpg');
		$imagick->clear();

		foreach (['original', 'sized'] as $key) {
			assert_true(is_file($results[$key]), "$name wrote $key file");
			$written = new Imagick($results[$key]);
			$geo = $written->getImageGeometry();
			$width = (int) $geo['width'];
			$height = (int) $geo['height'];
			$expectedW = $case[$key][0];
			$expectedH = $case[$key][1];
			assert_true(
				$width === $expectedW && $height === $expectedH,
				"$name $key is {$expectedW}x{$expectedH} (got {$width}x{$height})"
			);
			assert_true(
				leftover_orientation_is_safe($written),
				"$name $key has no leftover Orientation 6/8 tag"
			);
			assert_true(
				$case['check']($written, $width, $height),
				"$name $key pixels are {$case['pixels']}"
			);
			$written->clear();
		}
	}

	echo "All EXIF orientation checks passed.\n";
} finally {
	foreach (glob($workDir . '/*') ?: [] as $file) {
		@unlink($file);
	}
	@rmdir($workDir);
}
