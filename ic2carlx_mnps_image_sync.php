<?php

function openImageSyncDatabase($databasePath) {
	if (!extension_loaded('pdo_sqlite')) {
		throw new RuntimeException('The PDO SQLite driver is required for image synchronization.');
	}
	if (!is_string($databasePath) || $databasePath === '') {
		throw new InvalidArgumentException('An image synchronization database path is required.');
	}

	$database = new PDO('sqlite:' . $databasePath);
	$database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$database->exec('PRAGMA busy_timeout = 5000');
	$database->exec('CREATE TABLE IF NOT EXISTS image_sync (
		patron_id TEXT PRIMARY KEY,
		success_mtime INTEGER,
		success_size INTEGER,
		success_sha256 TEXT,
		attempt_mtime INTEGER,
		attempted_at TEXT NOT NULL,
		successful_upload_at INTEGER,
		result TEXT NOT NULL CHECK (result IN (\'success\', \'fail\')),
		error TEXT
	)');
	$columns = $database->query('PRAGMA table_info(image_sync)')->fetchAll(PDO::FETCH_ASSOC);
	if (!in_array('successful_upload_at', array_column($columns, 'name'), true)) {
		$database->exec('ALTER TABLE image_sync ADD COLUMN successful_upload_at INTEGER');
	}
	return $database;
}

function imageSyncAttemptTime($dateTime = null) {
	$timezone = new DateTimeZone('America/Chicago');
	if ($dateTime instanceof DateTimeInterface) {
		$dateTime = DateTimeImmutable::createFromInterface($dateTime)->setTimezone($timezone);
	} else {
		$dateTime = new DateTimeImmutable('now', $timezone);
	}
	return $dateTime->format('Y-m-d H:i:sP');
}

function saveImageSyncResult(PDO $database, $patronId, $mtime, $size, $result, $error = null, $sha256 = null, $uploaded = false) {
	$database->beginTransaction();
	try {
		$lookup = $database->prepare('SELECT patron_id FROM image_sync WHERE patron_id = ?');
		$lookup->execute(array((string)$patronId));
		$exists = $lookup->fetchColumn() !== false;
		$attemptedAt = imageSyncAttemptTime();
		$error = $error === null ? null : substr((string)$error, 0, 500);

		if ($result === 'success') {
			if ($exists) {
				$statement = $database->prepare('UPDATE image_sync SET success_mtime = ?, success_size = ?, success_sha256 = ?, attempt_mtime = ?, attempted_at = ?, result = ?, error = NULL WHERE patron_id = ?');
				$statement->execute(array($mtime, $size, $sha256, $mtime, $attemptedAt, $result, (string)$patronId));
			} else {
				$statement = $database->prepare('INSERT INTO image_sync (patron_id, success_mtime, success_size, success_sha256, attempt_mtime, attempted_at, result, error) VALUES (?, ?, ?, ?, ?, ?, ?, NULL)');
				$statement->execute(array((string)$patronId, $mtime, $size, $sha256, $mtime, $attemptedAt, $result));
			}
		} elseif ($exists) {
			$statement = $database->prepare('UPDATE image_sync SET attempt_mtime = ?, attempted_at = ?, result = ?, error = ? WHERE patron_id = ?');
			$statement->execute(array($mtime, $attemptedAt, 'fail', $error, (string)$patronId));
		} else {
			$statement = $database->prepare('INSERT INTO image_sync (patron_id, attempt_mtime, attempted_at, result, error) VALUES (?, ?, ?, ?, ?)');
			$statement->execute(array((string)$patronId, $mtime, $attemptedAt, 'fail', $error));
		}
		if ($uploaded) {
			$statement = $database->prepare('UPDATE image_sync SET successful_upload_at = ? WHERE patron_id = ?');
			$statement->execute(array(time(), (string)$patronId));
		}
		$database->commit();
	} catch (Throwable $exception) {
		if ($database->inTransaction()) {
			$database->rollBack();
		}
		throw $exception;
	}
}

function imageSyncFileVersion($path) {
	clearstatcache(true, $path);
	$mtime = @filemtime($path);
	$size = @filesize($path);
	if ($mtime === false || $size === false) {
		return null;
	}
	return array('mtime' => (int)$mtime, 'size' => (int)$size);
}

function imageSyncVersionsMatch($left, $right) {
	return $left !== null && $right !== null
		&& $left['mtime'] === $right['mtime']
		&& $left['size'] === $right['size'];
}

function commitImageSyncSuccess(PDO $database, $patronId, $path, $version, $sha256, $uploaded = false) {
	$latestVersion = imageSyncFileVersion($path);
	if (!imageSyncVersionsMatch($version, $latestVersion)) {
		saveImageSyncResult($database, $patronId, $version['mtime'], $version['size'], 'fail', 'Local image changed during CARL processing.', null, $uploaded);
		return false;
	}
	saveImageSyncResult($database, $patronId, $version['mtime'], $version['size'], 'success', null, $sha256, $uploaded);
	return true;
}

function acquireImageSyncLock($databasePath) {
	if (!is_string($databasePath) || $databasePath === '') {
		throw new InvalidArgumentException('An image synchronization database path is required.');
	}
	$lockHandle = @fopen($databasePath . '.image_sync.lock', 'c');
	if (!is_resource($lockHandle)) {
		throw new RuntimeException('Unable to open the image synchronization lock.');
	}
	if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
		fclose($lockHandle);
		throw new RuntimeException('Another image synchronization process is already running for this database.');
	}
	return $lockHandle;
}

function callImageSyncCallback($callback, $arguments) {
	$bufferLevel = ob_get_level();
	ob_start();
	try {
		return call_user_func_array($callback, $arguments);
	} catch (Throwable $exception) {
		return false;
	} finally {
		while (ob_get_level() > $bufferLevel) {
			ob_end_clean();
		}
	}
}

function imageSyncFailure(PDO $database, $patronId, $version, $message, $skipped = false) {
	saveImageSyncResult($database, $patronId, $version === null ? null : $version['mtime'], $version === null ? null : $version['size'], 'fail', $message);
	return array('success' => false, 'uploaded' => false, 'unchanged' => false, 'skipped' => $skipped, 'error' => $message);
}

function processPatronImage(PDO $database, $state, $imageFile, $wsdl, $debugMode, $reportMode, $client, $apiCaller, $imageReader) {
	$patronId = (string)$imageFile['patronId'];
	$imageFilePath = $imageFile['path'];
	$version = $imageFile['version'];
	if ($version === null) {
		return imageSyncFailure($database, $patronId, null, 'Unable to stat local image.', true);
	}
	if ($state && $state['result'] === 'success'
		&& (int)$state['success_mtime'] === $version['mtime']
		&& (int)$state['success_size'] === $version['size']) {
		return array('success' => true, 'uploaded' => false, 'unchanged' => true, 'skipped' => false, 'error' => null);
	}
	if (!is_readable($imageFilePath)) {
		return imageSyncFailure($database, $patronId, $version, 'Local image is not readable.', true);
	}

	$imageData = callImageSyncCallback($imageReader, array($imageFilePath));
	$readVersion = imageSyncFileVersion($imageFilePath);
	if (!is_string($imageData) || $imageData === '' || $readVersion === null) {
		return imageSyncFailure($database, $patronId, $version, 'Local image is empty or could not be read.', true);
	}
	if (!imageSyncVersionsMatch($version, $readVersion) || strlen($imageData) !== $readVersion['size']) {
		return imageSyncFailure($database, $patronId, $readVersion, 'Local image changed while it was being read.');
	}

	$imageHash = hash('sha256', $imageData);
	if ($state && !empty($state['success_sha256']) && hash_equals($state['success_sha256'], $imageHash)) {
		$success = commitImageSyncSuccess($database, $patronId, $imageFilePath, $readVersion, $imageHash);
		return array('success' => $success, 'uploaded' => false, 'unchanged' => $success, 'skipped' => false, 'error' => $success ? null : 'Local image changed during CARL processing.');
	}

	$request = new stdClass();
	$request->Modifiers = new stdClass();
	$request->Modifiers->DebugMode = $debugMode;
	$request->Modifiers->ReportMode = $reportMode;
	$request->SearchType = 'Patron ID';
	$request->SearchID = $patronId;
	$request->ImageType = 'Profile';
	if (!$state || empty($state['success_sha256'])) {
		$result = callImageSyncCallback($apiCaller, array($wsdl, 'getImage', $request, $patronId . ' : getImage', $client));
		if (!is_object($result) || !isset($result->success) || $result->success !== true || !isset($result->response) || !is_object($result->response)) {
			return imageSyncFailure($database, $patronId, $version, 'CARL image lookup failed or returned an ambiguous response.');
		}

		$carlImageData = null;
		if (property_exists($result->response, 'ImageData') && $result->response->ImageData !== null) {
			if (!is_string($result->response->ImageData)) {
				return imageSyncFailure($database, $patronId, $version, 'CARL returned an invalid image response.');
			}
			$carlImageData = $result->response->ImageData;
		}
		if ($carlImageData !== null && $imageData === $carlImageData) {
			$success = commitImageSyncSuccess($database, $patronId, $imageFilePath, $readVersion, $imageHash);
			return array('success' => $success, 'uploaded' => false, 'unchanged' => $success, 'skipped' => false, 'error' => $success ? null : 'Local image changed during CARL processing.');
		}
	}

	if (!imageSyncVersionsMatch($readVersion, imageSyncFileVersion($imageFilePath))) {
		return imageSyncFailure($database, $patronId, $readVersion, 'Local image changed before CARL upload.');
	}
	$request->ImageData = $imageData;
	$result = callImageSyncCallback($apiCaller, array($wsdl, 'updateImage', $request, $patronId . ' : updateImage', $client));
	if (!is_object($result) || !isset($result->success) || $result->success !== true) {
		return imageSyncFailure($database, $patronId, $version, 'CARL image upload failed.');
	}

	$success = commitImageSyncSuccess($database, $patronId, $imageFilePath, $readVersion, $imageHash, true);
	return array('success' => $success, 'uploaded' => $success, 'unchanged' => false, 'skipped' => false, 'error' => $success ? null : 'Local image changed during CARL processing.');
}

function imageSyncOption($options, $key, $environmentName, $defaultValue) {
	if (isset($options[$key]) && is_numeric($options[$key])) {
		return max(1, (int)$options[$key]);
	}
	$environmentValue = getenv($environmentName);
	if ($environmentValue !== false && is_numeric($environmentValue)) {
		return max(1, (int)$environmentValue);
	}
	return $defaultValue;
}

function imageSyncSchoolYearStart($dateTime = null) {
	$timezone = new DateTimeZone('America/Chicago');
	$now = $dateTime instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($dateTime)->setTimezone($timezone) : new DateTimeImmutable('now', $timezone);
	$year = (int)$now->format('Y') - ((int)$now->format('n') < 8 ? 1 : 0);
	return new DateTimeImmutable($year . '-08-01 00:00:00', $timezone);
}

function imageSyncDatabaseSummary(PDO $database, $dateTime = null) {
	$counts = array('success' => 0, 'fail' => 0);
	foreach ($database->query('SELECT result, COUNT(*) AS total FROM image_sync GROUP BY result') as $row) {
		$counts[$row['result']] = (int)$row['total'];
	}
	$start = imageSyncSchoolYearStart($dateTime);
	$statement = $database->prepare('SELECT COUNT(*) FROM image_sync WHERE successful_upload_at >= ? AND successful_upload_at < ?');
	$statement->execute(array($start->getTimestamp(), $start->modify('+1 year')->getTimestamp()));
	return array('counts' => $counts, 'schoolYearStart' => $start->format('Y-m-d'), 'schoolYearUploads' => (int)$statement->fetchColumn());
}

function sendImageSyncFailureReport($failures, $syncType, $recipients, $emailSender, $summary = null) {
	if (!$recipients) {
		echo "No MNPS image report recipients configured; report not sent.\n";
		return false;
	}
	if (!is_callable($emailSender)) {
		echo "MNPS image report sender is unavailable; report not sent.\n";
		return false;
	}

	$now = new DateTimeImmutable('now', new DateTimeZone('America/Chicago'));
	$date = $now->format('Y-m-d');
	$subject = 'MNPS ' . $syncType . ' image synchronization report - ' . $date;
	$lines = array('MNPS ' . $syncType . ' image synchronization summary for this run:');
	if ($summary !== null) {
		$lines[] = 'Successful CARL update attempts: ' . $summary['successfulUpdates'];
		$lines[] = 'Unsuccessful CARL update attempts: ' . $summary['failedUpdates'];
		$lines[] = 'Unsuccessful reconciliation attempts (including lookup and local file issues): ' . $summary['failedAttempts'];
		$lines[] = 'Images already OK (no upload needed): ' . $summary['unchanged'];
		$lines[] = 'Images still unsuccessful after retry: ' . count($failures);
		$lines[] = 'Candidates deferred before processing: ' . $summary['deferredCandidates'];
		$lines[] = 'Retries deferred: ' . $summary['deferredRetries'];
		$lines[] = '';
		$lines[] = 'SQLite image state totals (all stored records, including earlier runs):';
		$lines[] = 'Success: ' . $summary['database']['counts']['success'];
		$lines[] = 'Fail: ' . $summary['database']['counts']['fail'];
		if ($syncType === 'Students') {
			$lines[] = 'Students with confirmed CARL uploads since ' . $summary['database']['schoolYearStart'] . ': ' . $summary['database']['schoolYearUploads'];
			$lines[] = 'Only uploads recorded after successful-upload tracking was introduced are counted; earlier uploads are unknown.';
		}
	}
	if ($failures) {
		$lines[] = '';
		$lines[] = 'The following images remain eligible for a later run:';
	}
	foreach ($failures as $failure) {
		$lines[] = $failure['patronId'] . ': ' . $failure['error'];
	}
	$sent = callImageSyncCallback($emailSender, array($subject, implode("\n", $lines), $recipients));
	if ($sent !== true) {
		echo "MNPS image report delivery did not succeed.\n";
		return false;
	}
	echo "MNPS image synchronization report delivered.\n";
	return true;
}

function syncPatronImages($imageDirectory, $filenamePattern, $wsdl, $debugMode, $reportMode, $client, $apiCaller = 'callAPI', $imageReader = 'file_get_contents', $databasePath = null, $options = array()) {
	$lockHandle = acquireImageSyncLock($databasePath);
	try {
		return syncPatronImagesLocked($imageDirectory, $filenamePattern, $wsdl, $debugMode, $reportMode, $client, $apiCaller, $imageReader, $databasePath, $options);
	} finally {
		flock($lockHandle, LOCK_UN);
		fclose($lockHandle);
	}
}

function syncPatronImagesLocked($imageDirectory, $filenamePattern, $wsdl, $debugMode, $reportMode, $client, $apiCaller, $imageReader, $databasePath, $options) {
	$stats = array('checked' => 0, 'unchanged' => 0, 'uploaded' => 0, 'failed' => 0, 'skipped' => 0);
	if (!is_dir($imageDirectory)) {
		throw new RuntimeException('Image directory not found: ' . $imageDirectory);
	}
	$database = openImageSyncDatabase($databasePath);
	$stateLookup = $database->prepare('SELECT success_mtime, success_size, success_sha256, result FROM image_sync WHERE patron_id = ?');
	$startedAt = microtime(true);

	$imageFiles = array();
	foreach (new DirectoryIterator($imageDirectory) as $fileInfo) {
		$matches = array();
		if ($fileInfo->isFile() && preg_match($filenamePattern, $fileInfo->getFilename(), $matches) === 1) {
			$imageFiles[] = array('path' => $fileInfo->getPathname(), 'patronId' => $matches[1], 'version' => imageSyncFileVersion($fileInfo->getPathname()));
		}
	}
	usort($imageFiles, function ($left, $right) {
		$leftMtime = $left['version'] === null ? 0 : $left['version']['mtime'];
		$rightMtime = $right['version'] === null ? 0 : $right['version']['mtime'];
		if ($leftMtime === $rightMtime) {
			return strcmp($left['patronId'], $right['patronId']);
		}
		return $leftMtime < $rightMtime ? -1 : 1;
	});

	$pendingImages = array();
	$previousFailures = array();
	foreach ($imageFiles as $imageFile) {
		$stateLookup->execute(array((string)$imageFile['patronId']));
		$state = $stateLookup->fetch(PDO::FETCH_ASSOC);
		$version = $imageFile['version'];
		if ($state && $state['result'] === 'success' && $version !== null
			&& (int)$state['success_mtime'] === $version['mtime']
			&& (int)$state['success_size'] === $version['size']) {
			$stats['unchanged']++;
			continue;
		}
		$candidate = array('image' => $imageFile, 'state' => $state);
		if ($state && $state['result'] === 'fail') {
			$previousFailures[] = $candidate;
		} else {
			$pendingImages[] = $candidate;
		}
	}

	$timeBudget = min(3600, max(3, imageSyncOption($options, 'timeBudgetSeconds', 'IC2CARLX_IMAGE_SYNC_TIME_BUDGET_SECONDS', 3300)));
	$retryReserve = max(1, min(imageSyncOption($options, 'retryReserveSeconds', 'IC2CARLX_IMAGE_SYNC_RETRY_RESERVE_SECONDS', 1800), $timeBudget - 2));
	$reportReserve = max(1, min(imageSyncOption($options, 'reportReserveSeconds', 'IC2CARLX_IMAGE_SYNC_REPORT_RESERVE_SECONDS', 60), $timeBudget - 1));
	$maxCandidates = imageSyncOption($options, 'maxCandidates', 'IC2CARLX_IMAGE_SYNC_MAX_CANDIDATES', 1000);
	$mainDeadline = $startedAt + max(1, $timeBudget - $retryReserve);
	$retryDeadline = $startedAt + max(1, $timeBudget - $reportReserve);
	$mainFailures = array();
	$mainCount = 0;
	$report = array('successfulUpdates' => 0, 'failedUpdates' => 0, 'failedAttempts' => 0);
	$reportingApiCaller = function ($wsdl, $requestName, $request, $tag, $client) use ($apiCaller, &$report) {
		if ($requestName !== 'updateImage') {
			return call_user_func($apiCaller, $wsdl, $requestName, $request, $tag, $client);
		}
		$result = null;
		try {
			$result = call_user_func($apiCaller, $wsdl, $requestName, $request, $tag, $client);
			return $result;
		} finally {
			$key = is_object($result) && isset($result->success) && $result->success === true ? 'successfulUpdates' : 'failedUpdates';
			$report[$key]++;
		}
	};
	foreach (array_merge($pendingImages, $previousFailures) as $candidate) {
		if ($mainCount >= $maxCandidates || microtime(true) >= $mainDeadline) {
			break;
		}
		$mainCount++;
		$stats['checked']++;
		$result = processPatronImage($database, $candidate['state'], $candidate['image'], $wsdl, $debugMode, $reportMode, $client, $reportingApiCaller, $imageReader);
		if ($result['success']) {
			$stats['uploaded'] += $result['uploaded'] ? 1 : 0;
			$stats['unchanged'] += $result['unchanged'] ? 1 : 0;
		} else {
			$report['failedAttempts']++;
			$mainFailures[] = array('image' => $candidate['image'], 'error' => $result['error']);
		}
	}

	$persistentFailures = array();
	$deferredRetries = 0;
	foreach ($mainFailures as $failure) {
		if (microtime(true) >= $retryDeadline) {
			$deferredRetries++;
			continue;
		}
		$imageFile = $failure['image'];
		$imageFile['version'] = imageSyncFileVersion($imageFile['path']);
		$stateLookup->execute(array((string)$imageFile['patronId']));
		$state = $stateLookup->fetch(PDO::FETCH_ASSOC);
		$result = processPatronImage($database, $state, $imageFile, $wsdl, $debugMode, $reportMode, $client, $reportingApiCaller, $imageReader);
		if ($result['success']) {
			$stats['uploaded'] += $result['uploaded'] ? 1 : 0;
			$stats['unchanged'] += $result['unchanged'] ? 1 : 0;
		} else {
			$report['failedAttempts']++;
			$persistentFailures[] = array('patronId' => (string)$imageFile['patronId'], 'error' => $result['error'], 'skipped' => $result['skipped']);
		}
	}

	$stats['failed'] = count($persistentFailures);
	foreach ($persistentFailures as $failure) {
		if ($failure['skipped']) {
			$stats['skipped']++;
		}
	}
	if ($deferredRetries > 0) {
		echo 'Image retry pass deferred ' . $deferredRetries . ' item(s) to a later run. They remain queued. ' . "\n";
	}
	$report['unchanged'] = $stats['unchanged'];
	$report['deferredCandidates'] = count($pendingImages) + count($previousFailures) - $mainCount;
	$report['deferredRetries'] = $deferredRetries;
	$report['database'] = imageSyncDatabaseSummary($database);
	$syncType = $options['syncType'] ?? 'Patron';
	$emailSender = $options['emailSender'] ?? 'sendEmail';
	sendImageSyncFailureReport($persistentFailures, $syncType, $options['emailRecipients'] ?? null, $emailSender, $report);

	return $stats;
}

?>