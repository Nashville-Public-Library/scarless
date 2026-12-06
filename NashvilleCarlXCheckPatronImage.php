<?php

//////////////////// COMPARE LOCAL PATRON IMAGES AGAINST CARLX ////////////////////
// SYNTAX: php NashvilleCarlXCheckPatronImage.php [--start=190000000] [--stop=190999999] [--single=190000001] [--list=190000001,190000002] [--file=../data/NashvilleCarlXCheckPatronImage.csv] --type=both --mtime='>=2026-12-02'
// --file accepts the path above or its basename; use one patron ID per line. Blank lines are ignored.
// --list and --file combine their IDs; the resulting selection is intersected with --start, --stop, and --single.

function getPatronIdFilter($list, $file) {
	if ($list === null && $file === null) {
		return null;
	}
	$ids = [];
	$values = [];
	if ($list !== null) {
		if (!is_string($list) || $list === '') {
			throw new InvalidArgumentException('--list requires a comma-delimited list of patron IDs.');
		}
		$values = explode(',', $list);
	}
	if ($file !== null) {
		$lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if ($lines === false) {
			throw new InvalidArgumentException('Unable to read patron ID file: ' . $file);
		}
		foreach ($lines as $line) {
			if (trim($line) !== '') {
				$values[] = $line;
			}
		}
	}
	foreach ($values as $value) {
		$value = trim($value);
		$normalized = ltrim($value, '0');
		$normalized = $normalized === '' ? '0' : $normalized;
		$max = (string)PHP_INT_MAX;
		if (!preg_match('/^\d+$/D', $value) || strlen($normalized) > strlen($max)
			|| (strlen($normalized) === strlen($max) && strcmp($normalized, $max) > 0)) {
			throw new InvalidArgumentException('Invalid patron ID: ' . $value);
		}
		$ids[(int)$value] = true;
	}
	return $ids;
}

function getPatronImageFiles($directory, $start = 0, $stop = null, $single = null, $patronIds = null) {
	$imageFiles = [];
	foreach (new DirectoryIterator($directory) as $fileinfo) {
		$fileInt = (int)$fileinfo->getBasename('.jpg');
		if ($fileinfo->isFile() && $fileInt >= $start && ($stop === null || $fileInt <= $stop) && ($single === null || $fileInt === $single)
			&& ($patronIds === null || isset($patronIds[$fileInt]))) {
			$imageFiles[] = new SplFileInfo($fileinfo->getPathname());
		}
	}
	usort($imageFiles, function ($a, $b) {
		return (int)$a->getBasename('.jpg') <=> (int)$b->getBasename('.jpg');
	});
	return $imageFiles;
}

if (!isset($_SERVER['SCRIPT_FILENAME']) || realpath($_SERVER['SCRIPT_FILENAME']) !== realpath(__FILE__)) {
	return;
}

date_default_timezone_set('America/Chicago');
$options = getopt("",["start:","stop:","single:","list:","file:","type:","mtime:","mtime-operator:"]);
$start = isset($options['start']) ? (int)$options['start'] : 0;
$stop = isset($options['stop']) ? (int)$options['stop'] : null;
$single = isset($options['single']) ? (int)$options['single'] : null;
$patronFile = '../data/NashvilleCarlXCheckPatronImage.csv';
try {
	foreach (['list', 'file'] as $option) {
		foreach ($argv as $argument) {
			if (($argument === '--' . $option || strpos($argument, '--' . $option . '=') === 0) && !isset($options[$option])) {
				throw new InvalidArgumentException('--' . $option . ' requires a value.');
			}
		}
	}
	if (isset($options['file'])) {
		$fileOption = $options['file'];
		if (!is_string($fileOption) || ($fileOption !== basename($patronFile) && $fileOption !== $patronFile
			&& (realpath($fileOption) === false || realpath($fileOption) !== realpath($patronFile)))) {
			throw new InvalidArgumentException('--file must identify ' . $patronFile . '.');
		}
	}
	$patronIds = getPatronIdFilter($options['list'] ?? null, isset($options['file']) ? $patronFile : null);
} catch (InvalidArgumentException $exception) {
	fwrite(STDERR, $exception->getMessage() . "\n");
	exit(1);
}
$type = $options['type'] ?? 'both';
$mtimeDate = $options['mtime'] ?? null;
$mtimeOperator = $options['mtime-operator'] ?? null;

// Preserve embedded equals signs that getopt may treat as separators.
if ($mtimeDate === null || is_string($mtimeDate)) {
	foreach ($argv as $argument) {
		if (strpos($argument, '--mtime=') === 0) {
			$mtimeDate = substr($argument, strlen('--mtime='));
			break;
		}
	}
}
if ($mtimeOperator === null && in_array('--mtime-operator=', $argv, true)) {
	$mtimeOperator = '';
}

if ($mtimeDate !== null || $mtimeOperator !== null || in_array('--mtime', $argv, true) || in_array('--mtime-operator', $argv, true)) {
	if (!is_string($mtimeDate) || !preg_match('/^(<=|>=|<|>|=)?(\d{4})-(\d{2})-(\d{2})$/D', $mtimeDate, $dateParts)
		|| !checkdate((int)$dateParts[3], (int)$dateParts[4], (int)$dateParts[2])
		|| ($mtimeOperator !== null && (!in_array($mtimeOperator, ['<', '>', '=', '<=', '>='], true) || $dateParts[1] !== ''))) {
		fwrite(STDERR, "Use --mtime='[<|>|=|<=|>=]YYYY-MM-DD' (default operator: =).\n");
		exit(1);
	}
	$mtimeOperator = $mtimeOperator ?? ($dateParts[1] !== '' ? $dateParts[1] : '=');
	$mtimeDate = $dateParts[2] . '-' . $dateParts[3] . '-' . $dateParts[4];
}

require_once 'ic2carlx_put_carlx.php';

$startTime 				= microtime(true);
$configArray            = parse_ini_file('../config.pwd.ini', true, INI_SCANNER_RAW);
$patronApiWsdl          = $configArray['Catalog']['patronApiWsdl'];
$patronApiDebugMode     = $configArray['Catalog']['patronApiDebugMode'];
$patronApiReportMode    = $configArray['Catalog']['patronApiReportMode'];
$reportPath             = '../data/';
if (!empty($configArray['Infinite Campus']['staffSubDir'])) {
	$staffSubDir = $configArray['Infinite Campus']['staffSubDir'];
} else {
	$staffSubDir = 'staff';
}
if (!empty($configArray['Infinite Campus']['studentSubDir'])) {
	$studentSubDir = $configArray['Infinite Campus']['studentSubDir'];
} else {
	$studentSubDir = 'students';
}

function getImageDataFromResponse($response) {
	// Ensure the response is an object
	if (!is_object($response)) {
		throw new InvalidArgumentException('Expected an object as the response.');
	}
	// Navigate through the object structure
	if (!isset($response->response->ImageData)) {
		echo "WARNING: No ImageData\n";
//		throw new InvalidArgumentException('Expected an object property named "ImageData".');
	} else {
		$imageData = $response->response->ImageData;
		return $imageData;
	}
}

$imageFiles = [];

if ($type === 'staff' || $type === 'both') {
	$staffImageFiles = getPatronImageFiles("../data/images/$staffSubDir", $start, $stop, $single, $patronIds);
}

if ($type === 'student' || $type === 'both') {
	$studentImageFiles = getPatronImageFiles("../data/images/$studentSubDir", $start, $stop, $single, $patronIds);
}

if (!empty($staffImageFiles) && !empty($studentImageFiles)) {
	$imageFiles = array_merge($staffImageFiles, $studentImageFiles);
} elseif (!empty($staffImageFiles)) {
	$imageFiles = $staffImageFiles;
} elseif (!empty($studentImageFiles)) {
	$imageFiles = $studentImageFiles;
}

$client = new SOAPClient($patronApiWsdl, array('connection_timeout' => 1, 'features' => SOAP_WAIT_ONE_WAY_CALLS, 'trace' => 1));
foreach ($imageFiles as $fileInfo) {
	$file = $fileInfo->getFilename();
	$imageFilePath = $fileInfo->getPathname();
	$mtime = $fileInfo->getMTime();
	if ($mtimeDate !== null) {
		$comparison = strcmp(date('Y-m-d', $mtime), $mtimeDate);
		$matchesMtime = ($mtimeOperator === '<' && $comparison < 0)
			|| ($mtimeOperator === '>' && $comparison > 0)
			|| ($mtimeOperator === '=' && $comparison === 0)
			|| ($mtimeOperator === '<=' && $comparison <= 0)
			|| ($mtimeOperator === '>=' && $comparison >= 0);
		if (!$matchesMtime) {
			continue;
		}
	}
	$matches = [];
	if ($fileInfo->isFile() && preg_match('/^(190\d{6}|\d{6,7}).jpg$/i', $file, $matches) === 1) {
		$imageBin = file_get_contents($imageFilePath);
		$imageHex = bin2hex($imageBin);
		$requestName = 'getImage';
		$tag = $matches[1] . ' : ' . $requestName;
		$request = new stdClass();
		$request->Modifiers = new stdClass();
		$request->Modifiers->DebugMode = $patronApiDebugMode;
		$request->Modifiers->ReportMode = $patronApiReportMode;
		$request->SearchType = 'Patron ID';
		$request->SearchID = $matches[1]; // Patron ID
		$request->ImageType = 'Profile'; // Patron Profile Picture vs. Signature
		$result = callAPI($patronApiWsdl, $requestName, $request, $tag, $client);
		$imageCarl = '';
		if ($result) {
			$imageCarl = getImageDataFromResponse($result);
		}

		if ($imageBin !== $imageCarl) {
			echo "Local does not match CarlX: $imageFilePath\n";
			$requestName = 'updateImage';
			$tag = $matches[1] . ' : ' . $requestName;
			$imageData = file_get_contents($imageFilePath);
			$request->ImageData = $imageData;
			$result = callAPI($patronApiWsdl, $requestName, $request, $tag, $client);
		}
	}
}

?>