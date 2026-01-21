<?php
/**
 * Скрипт для получения списка файлов и папок из Bitrix24 через REST API
 * Использует метод disk.folder.getchildren
 */

// Подключаем конфигурацию
require_once 'bitrix24_config.php';

/**
 * Функция для вызова метода Bitrix24 API
 *
 * @param string $method Название метода API
 * @param array $params Параметры вызова
 * @return array|false Результат вызова API или false в случае ошибки
 */

function callBitrix24API($method, $params = []) {
    global $bitrixWebhook;
    
    // Формируем URL для вызова метода
    $url = $bitrixWebhook . $method . '.json';
    
    // Подготавливаем POST данные
    $postData = http_build_query($params);
    
    // Выполняем запрос через cURL
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/x-www-form-urlencoded',
        'Content-Length: ' . strlen($postData)
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    // Проверяем результат
    if ($httpCode === 200 && !empty($response)) {
        return json_decode($response, true);
    } else {
        error_log("Ошибка вызова API Bitrix24: HTTP $httpCode, ошибка: $error, ответ: $response");
        return false;
    }
}

/**
 * Функция для получения списка файлов и папок в указанной папке
 *
 * @param int $folderId ID папки
 * @param array $filter Фильтр (опционально)
 * @param array $order Сортировка (опционально)
 * @param int $start Смещение для пагинации (опционально)
 * @return array|false Результат вызова API или false в случае ошибки
 */
function getFolderContents($folderId, $filter = [], $order = [], $start = 0) {
    // Проверка обязательного параметра
    if (empty($folderId)) {
        error_log("Не указан обязательный параметр ID папки");
        return false;
    }
    
    // Подготовка параметров для вызова API
    $params = [
        'id' => $folderId
    ];
    
    // Добавляем опциональные параметры
    if (!empty($filter)) {
        $params['filter'] = $filter;
    }
    
    if (!empty($order)) {
        $params['order'] = $order;
    }
    
    if ($start > 0) {
        $params['start'] = $start;
    }
    
    // Вызываем метод API
    return callBitrix24API('disk.folder.getchildren', $params);
}

/**
 * Функция для получения всех файлов и папок в указанной папке с учетом постраничной навигации
 *
 * @param int $folderId ID папки
 * @param array $filter Фильтр (опционально)
 * @param array $order Сортировка (опционально)
 * @return array|false Результат вызова API или false в случае ошибки
 */
function getAllFolderContents($folderId, $filter = [], $order = []) {
    // Проверка обязательного параметра
    if (empty($folderId)) {
        error_log("Не указан обязательный параметр ID папки");
        return false;
    }
    
    $allResults = [];
    $start = 0;
    $totalResults = 0;
    $pagesProcessed = 0;
    $maxPages = 100; // Ограничение на количество страниц для предотвращения бесконечного цикла
    
    do {
        // Подготовка параметров для вызова API
        $params = [
            'id' => $folderId
        ];
        
        // Добавляем опциональные параметры
        if (!empty($filter)) {
            $params['filter'] = $filter;
        }
        
        if (!empty($order)) {
            $params['order'] = $order;
        }
        
        if ($start > 0) {
            $params['start'] = $start;
        }
        
        // Вызываем метод API
        $result = callBitrix24API('disk.folder.getchildren', $params);
        
        // Проверяем результат
        if (!$result) {
            error_log("Ошибка при получении содержимого папки ID: {$folderId}");
            return false;
        }
        
        if (isset($result['error'])) {
            error_log("Ошибка API при получении содержимого папки ID: {$folderId}, код: {$result['error']}, описание: {$result['error_description']}");
            return false;
        }
        
        // Проверяем наличие результатов
        if (!isset($result['result']) || !is_array($result['result'])) {
            error_log("Некорректный формат ответа API при получении содержимого папки ID: {$folderId}");
            return false;
        }
        
        // Добавляем результаты к общему массиву
        $allResults = array_merge($allResults, $result['result']);
        
        // Обновляем общее количество результатов
        if (isset($result['total'])) {
            $totalResults = $result['total'];
        } else {
            $totalResults = count($allResults);
        }
        
        // Проверяем наличие параметра next для постраничной навигации
        if (isset($result['next']) && is_numeric($result['next'])) {
            $start = $result['next'];
            $pagesProcessed++;
            
            // Добавляем небольшую задержку для предотвращения превышения лимита запросов
            usleep(100000); // 0.1 секунды
        } else {
            // Если нет параметра next, значит все данные получены
            break;
        }
        
        // Проверка на превышение максимального количества страниц
        if ($pagesProcessed >= $maxPages) {
            error_log("Превышено максимальное количество страниц ({$maxPages}) при получении содержимого папки ID: {$folderId}");
            break;
        }
        
    } while (true);
    
    // Формируем итоговый результат
    return [
        'result' => $allResults,
        'total' => $totalResults
    ];
}

/**
 * Функция для получения списка хранилищ
 *
 * @param array $filter Фильтр (опционально)
 * @param int $start Смещение для пагинации (опционально)
 * @return array|false Результат вызова API или false в случае ошибки
 */
function getStorageList($filter = [], $start = 0) {
    $params = [];
    
    if (!empty($filter)) {
        $params['filter'] = $filter;
    }
    
    if ($start > 0) {
        $params['start'] = $start;
    }
    
    return callBitrix24API('disk.storage.getlist', $params);
}

/**
 * Функция для форматирования размера файла
 *
 * @param int $bytes Размер в байтах
 * @return string Отформатированный размер
 */
function formatFileSize($bytes) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    
    $bytes /= pow(1024, $pow);
    
    return round($bytes, 2) . ' ' . $units[$pow];
}

/**
 * Функция для форматирования даты
 *
 * @param string $dateString Дата в формате ISO 8601
 * @return string Отформатированная дата
 */
function formatDate($dateString) {
    $date = new DateTime($dateString);
    return $date->format('d.m.Y H:i');
}

/**
 * Функция для вывода списка файлов и папок
 *
 * @param array $result Результат вызова API
 * @param int $folderId ID папки
 * @return void
 */
function displayFolderContents($result, $folderId) {
    // Проверяем формат данных и извлекаем результаты
    $items = null;
    $total = 0;
    
    if (isset($result['result'])) {
        // Новый формат данных (с постраничной навигацией)
        $items = $result['result'];
        $total = isset($result['total']) ? $result['total'] : count($items);
    } elseif (is_array($result)) {
        // Старый формат данных
        $items = isset($result['result']) ? $result['result'] : $result;
        $total = count($items);
    }
    
    if (!$items) {
        echo "Ошибка при получении содержимого папки\n";
        return;
    }
    
    if (isset($result['error'])) {
        echo "Ошибка API: {$result['error']}\n";
        echo "Описание: {$result['error_description']}\n";
        return;
    }
    
    if (empty($items)) {
        echo "Папка пуста или у вас нет прав на просмотр содержимого\n";
        return;
    }
    
    echo "Список файлов и папок в папке ID: {$folderId}\n";
    echo str_repeat("-", 50) . "\n";
    
    $fileCount = 0;
    $folderCount = 0;
    
    foreach ($items as $item) {
        if ($item['TYPE'] === 'folder') {
            $folderCount++;
            echo "[ПАПКА] {$item['NAME']}\n";
            echo "        ID: {$item['ID']} Дата создания: " . formatDate($item['CREATE_TIME']) . "\n";
        } else {
            $fileCount++;
            echo "[ФАЙЛ]  {$item['NAME']}\n";
            echo "        ID: {$item['ID']} Дата создания: " . formatDate($item['CREATE_TIME']) . "\n";
            if (isset($item['SIZE'])) {
                echo "        Размер: " . formatFileSize($item['SIZE']) . "\n";
            }
        }
        echo "\n";
    }
    
    echo "Всего: {$folderCount} папок, {$fileCount} файлов\n";
    echo "Общее количество элементов: " . $total . "\n";
}


// Основная часть скрипта
echo "Получение списка файлов и папок из Bitrix24...\n\n";

// Получаем список хранилищ
echo "Получение списка хранилищ...\n";
$storages = getStorageList();

if ($storages && !isset($storages['error'])) {
    echo "Список доступных хранилищ:\n";
    echo str_repeat("-", 50) . "\n";
    
    foreach ($storages['result'] as $storage) {
        echo "ID: {$storage['ID']} Название: {$storage['NAME']}\n";
    }
    echo "\n";
} else {
    echo "Не удалось получить список хранилищ\n";
    if ($storages && isset($storages['error'])) {
        echo "Ошибка: {$storages['error']} - {$storages['error_description']}\n";
    }
    echo "\n";
}

// Получаем корневую папку первого доступного хранилища
$folderId = null;
$storageId = null;
// Используем хранилище с ID = 1 (Администратор Битрикс24) по умолчанию
$targetStorageId = 1;
$targetStorage = null;

// Проверяем, переданы ли ID хранилища и дополнительной папки в аргументах командной строки
if (isset($argv[1]) && is_numeric($argv[1])) {
    $targetStorageId = (int)$argv[1];
    echo "Используем ID хранилища из аргумента командной строки: {$targetStorageId}\n\n";
}

// Проверяем, передан ли ID дополнительной папки в аргументах командной строки
$additionalFolderId = 182768; // Значение по умолчанию
if (isset($argv[2]) && is_numeric($argv[2])) {
    $additionalFolderId = (int)$argv[2];
    echo "Используем ID дополнительной папки из аргумента командной строки: {$additionalFolderId}\n\n";
}

// Ищем нужное хранилище в списке
if ($storages && !isset($storages['error']) && !empty($storages['result'])) {
    foreach ($storages['result'] as $storage) {
        if ($storage['ID'] == $targetStorageId) {
            $targetStorage = $storage;
            break;
        }
    }
}

if ($targetStorage) {
    $storageId = $targetStorage['ID'];
    echo "Используем хранилище: {$targetStorage['NAME']} (ID: {$storageId})\n\n";
    
    // Получаем содержимое корневой папки хранилища
    $storageContents = callBitrix24API('disk.storage.getchildren', ['id' => $storageId]);
    
    if ($storageContents && !isset($storageContents['error']) && !empty($storageContents['result'])) {
        // Ищем папку с наибольшим количеством элементов
        $maxItems = 0;
        $selectedFolder = null;
        
        foreach ($storageContents['result'] as $item) {
            if ($item['TYPE'] === 'folder') {
                // Получаем содержимое этой папки для определения количества элементов
                $folderContents = getFolderContents($item['ID']);
                if ($folderContents && !isset($folderContents['error']) && isset($folderContents['total'])) {
                    $itemCount = $folderContents['total'];
                    echo "Папка '{$item['NAME']}' (ID: {$item['ID']}) содержит {$itemCount} элементов\n";
                    if ($itemCount > $maxItems) {
                        $maxItems = $itemCount;
                        $selectedFolder = $item;
                    }
                }
            }
        }
        
        // Если нашли папку с элементами, используем её
        if ($selectedFolder !== null) {
            $folderId = $selectedFolder['ID'];
            echo "Используем папку с наибольшим количеством элементов: {$selectedFolder['NAME']} (ID: {$selectedFolder['ID']})\n\n";
        } else {
            // Если папок с элементами нет, используем ID первой папки из корня хранилища
            foreach ($storageContents['result'] as $item) {
                if ($item['TYPE'] === 'folder') {
                    $folderId = $item['ID'];
                    echo "Используем папку: {$item['NAME']} (ID: {$item['ID']})\n\n";
                    break;
                }
            }
            
            // Если папок нет, используем корневую папку хранилища
            if ($folderId === null) {
                $folderId = $storageContents['result'][0]['ID'];
                echo "Используем элемент: {$storageContents['result'][0]['NAME']} (ID: {$folderId})\n\n";
            }
        }
    } else {
        echo "Не удалось получить содержимое хранилища\n";
        if ($storageContents && isset($storageContents['error'])) {
            echo "Ошибка: {$storageContents['error']} - {$storageContents['error_description']}\n";
        }
        echo "\n";
    }
}

// Если не удалось получить ID папки из хранилища, используем ID корневой папки нужного хранилища
if ($folderId === null && $targetStorage) {
    $storageId = $targetStorage['ID'];
    $folderId = $storageId;
    echo "Используем хранилище как папку: {$targetStorage['NAME']} (ID: {$folderId})\n\n";
} else if ($folderId === null) {
    // Если нужное хранилище не найдено, используем первое из списка
    if ($storages && !isset($storages['error']) && !empty($storages['result'])) {
        $firstStorage = $storages['result'][0];
        $storageId = $firstStorage['ID'];
        $folderId = $storageId;
        echo "Используем хранилище как папку: {$firstStorage['NAME']} (ID: {$folderId})\n\n";
    }
}

// Получаем содержимое папки
echo "Получение содержимого корня хранилища...\n";
// Получаем содержимое корня выбранного хранилища
if ($storageId) {
    $result = callBitrix24API('disk.storage.getchildren', ['id' => $storageId]);
    
    // Выводим результаты
    if ($result && isset($result['result'])) {
        displayFolderContents($result, $storageId);
        echo "Общее количество элементов: " . (isset($result['total']) ? $result['total'] : count($result['result'])) . "\n";
    } else {
        echo "Не удалось получить содержимое хранилища\n";
        if ($result && isset($result['error'])) {
            echo "Ошибка: {$result['error']} - {$result['error_description']}\n";
        }
    }
    
    // Дополнительно получаем содержимое указанной папки, если она существует
    $additionalFolderFound = false;
    
    // Проверяем, существует ли указанная папка в корне хранилища
    if (isset($result['result']) && is_array($result['result'])) {
        foreach ($result['result'] as $item) {
            if ($item['ID'] == $additionalFolderId && $item['TYPE'] == 'folder') {
                $additionalFolderFound = true;
                break;
            }
        }
    }
    
    // Если папка найдена, получаем её содержимое
    if ($additionalFolderFound) {
        echo "\nПолучение содержимого дополнительной папки ID: {$additionalFolderId}...\n";
        $additionalResult = getAllFolderContents($additionalFolderId);
        
        if ($additionalResult && isset($additionalResult['result'])) {
            displayFolderContents($additionalResult, $additionalFolderId);
            echo "Общее количество элементов: " . $additionalResult['total'] . "\n";
        } else {
            echo "Не удалось получить содержимое дополнительной папки\n";
            if ($additionalResult && isset($additionalResult['error'])) {
                echo "Ошибка: {$additionalResult['error']} - {$additionalResult['error_description']}\n";
            }
        }
    } else {
        echo "\nДополнительная папка ID: {$additionalFolderId} не найдена в корне хранилища\n";
        
        // Проверяем, существует ли папка с указанным ID вообще (не только в корне)
        echo "\nПроверка существования папки ID: {$additionalFolderId}...\n";
        $folderCheck = getFolderContents($additionalFolderId);
        
        if ($folderCheck && !isset($folderCheck['error']) && isset($folderCheck['result'])) {
            echo "Папка ID: {$additionalFolderId} существует. Получение её содержимого...\n";
            $additionalResult = getAllFolderContents($additionalFolderId);
            
            if ($additionalResult && isset($additionalResult['result'])) {
                displayFolderContents($additionalResult, $additionalFolderId);
                echo "Общее количество элементов: " . $additionalResult['total'] . "\n";
            } else {
                echo "Не удалось получить содержимое дополнительной папки\n";
                if ($additionalResult && isset($additionalResult['error'])) {
                    echo "Ошибка: {$additionalResult['error']} - {$additionalResult['error_description']}\n";
                }
            }
        } else {
            echo "Папка ID: {$additionalFolderId} не существует или недоступна\n";
        }
    }
} else {
    echo "Не удалось определить ID хранилища для получения содержимого\n";
}

?>