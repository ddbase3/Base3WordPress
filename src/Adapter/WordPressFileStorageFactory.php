<?php declare(strict_types=1);

namespace Base3\Base3WordPress\Adapter;

use Base3\ResourceFoundation\Api\IFileStorage;
use Base3\ResourceFoundation\Api\IFileStorageFactory;
use RuntimeException;

final class WordPressFileStorageFactory implements IFileStorageFactory {

	public function openStorage(string $id, string $mode): IFileStorage {
		if (!preg_match('/^[a-zA-Z0-9_-]{1,160}$/', $id) || !preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $mode)) {
			throw new RuntimeException('Invalid BASE3 file storage identifier.');
		}
		return new WordPressFileStorage(DIR_LOCAL . 'storage/' . $mode . '/' . $id);
	}
}
