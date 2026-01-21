<?php
/**
 * Интерактивный файловый менеджер для Bitrix24
 * Позволяет навигировать по хранилищам и папкам через командную строку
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
 * Функция для получения ввода пользователя из командной строки
 *
 * @return string Введенные пользователем данные
 */
function getUserInput() {
    $handle = fopen("php://stdin", "r");
    $input = trim(fgets($handle));
    fclose($handle);
    return $input;
}

/**
 * Функция для отображения списка хранилищ и выбора одного из них
 *
 * @param array $storages Список хранилищ
 * @return int|null ID выбранного хранилища или null для выхода
 */
function selectStorage($storages) {
    echo "\n=== СПИСОК КОРНЕВЫХ ХРАНИЛИЩ ===\n";
    echo str_repeat("-", 50) . "\n";
    
    // Отображаем список хранилищ с номерами
    $storageList = [];
    $index = 1;
    
    foreach ($storages['result'] as $storage) {
        echo "[{$index}] {$storage['NAME']} (ID: {$storage['ID']})\n";
        $storageList[$index] = $storage['ID'];
        $index++;
    }
    
    echo "[0] Выйти из программы\n";
    echo str_repeat("-", 50) . "\n";
    echo "Введите номер хранилища для просмотра содержимого (0 для выхода): ";
    
    $input = getUserInput();
    
    // Проверяем, хочет ли пользователь выйти
    if ($input === '0') {
        return null;
    }
    
    // Проверяем, является ли ввод корректным номером
    if (is_numeric($input) && isset($storageList[(int)$input])) {
        return $storageList[(int)$input];
    } else {
        echo "Некорректный ввод. Пожалуйста, введите номер из списка.\n";
        return selectStorage($storages); // Рекурсивно запрашиваем ввод снова
    }
}

/**
 * Функция для отображения содержимого папки и выбора элемента
 *
 * @param array $folderContents Содержимое папки
 * @param int $folderId ID текущей папки
 * @param string $folderName Название текущей папки
 * @return array Массив с информацией о выбранном элементе или действие
 */
function selectFolderItem($folderContents, $folderId, $folderName = "Текущая папка") {
    echo "\n=== СОДЕРЖИМОЕ ПАПКИ: {$folderName} (ID: {$folderId}) ===\n";
    echo str_repeat("-", 50) . "\n";
    
    // Отображаем содержимое папки с номерами
    $itemList = [];
    $index = 1;
    $folderCount = 0;
    $fileCount = 0;
    
    // Сначала отображаем папки
    foreach ($folderContents['result'] as $item) {
        if ($item['TYPE'] === 'folder') {
            echo "[{$index}] [ПАПКА] {$item['NAME']}\n";
            $itemList[$index] = $item;
            $index++;
            $folderCount++;
        }
    }
    
    // Затем отображаем файлы
    foreach ($folderContents['result'] as $item) {
        if ($item['TYPE'] !== 'folder') {
            echo "[{$index}] [ФАЙЛ] {$item['NAME']}\n";
            $itemList[$index] = $item;
            $index++;
            $fileCount++;
        }
    }
    
    echo str_repeat("-", 50) . "\n";
    echo "Папок: {$folderCount}, Файлов: {$fileCount}\n";
    echo "[0] Вернуться к списку хранилищ\n";
    echo "[-1] Выйти из программы\n";
    echo str_repeat("-", 50) . "\n";
    echo "Введите номер элемента для перехода (0 для возврата к хранилищам, -1 для выхода): ";
    
    $input = getUserInput();
    
    // Проверяем, хочет ли пользователь вернуться к хранилищам
    if ($input === '0') {
        return ['action' => 'back_to_storages'];
    }
    
    // Проверяем, хочет ли пользователь выйти
    if ($input === '-1') {
        return ['action' => 'exit'];
    }
    
    // Проверяем, является ли ввод корректным номером
    if (is_numeric($input) && isset($itemList[(int)$input])) {
        return ['action' => 'select_item', 'item' => $itemList[(int)$input]];
    } else {
        echo "Некорректный ввод. Пожалуйста, введите номер из списка.\n";
        return selectFolderItem($folderContents, $folderId, $folderName);
    }
}

/**
 * Основная функция интерактивного менеджера
 */
function runInteractiveExplorer() {
    echo "=== ИНТЕРАКТИВНЫЙ ФАЙЛОВЫЙ МЕНЕДЖЕР BITRIX24 ===\n";
    echo "Добро пожаловать в интерактивный файловый менеджер Bitrix24!\n";
    
    // Получаем список хранилищ
    $storages = getStorageList();
    
    if (!$storages || isset($storages['error'])) {
        echo "Ошибка при получении списка хранилищ.\n";
        if ($storages && isset($storages['error'])) {
            echo "Ошибка: {$storages['error']} - {$storages['error_description']}\n";
        }
        return;
    }
    
    // Основной цикл программы
    while (true) {
        // Отображаем список хранилищ и получаем выбор пользователя
        $selectedStorageId = selectStorage($storages);
        
        // Если пользователь выбрал выход, завершаем программу
        if ($selectedStorageId === null) {
            echo "Спасибо за использование файлового менеджера. До свидания!\n";
            break;
        }
        
        // Получаем содержимое выбранного хранилища
        $folderContents = callBitrix24API('disk.storage.getchildren', ['id' => $selectedStorageId]);
        
        if (!$folderContents || isset($folderContents['error'])) {
            echo "Ошибка при получении содержимого хранилища.\n";
            if ($folderContents && isset($folderContents['error'])) {
                echo "Ошибка: {$folderContents['error']} - {$folderContents['error_description']}\n";
            }
            continue; // Возвращаемся к выбору хранилища
        }
        
        // Получаем имя хранилища
        $storageName = "Хранилище";
        foreach ($storages['result'] as $storage) {
            if ($storage['ID'] == $selectedStorageId) {
                $storageName = $storage['NAME'];
                break;
            }
        }
        
        // Цикл навигации по папкам
        $currentFolderId = $selectedStorageId;
        $currentFolderName = $storageName;
        
        while (true) {
            // Отображаем содержимое текущей папки и получаем выбор пользователя
            $selection = selectFolderItem($folderContents, $currentFolderId, $currentFolderName);
            
            // Обрабатываем выбор пользователя
            if ($selection['action'] === 'back_to_storages') {
                // Возвращаемся к списку хранилищ
                break;
            } elseif ($selection['action'] === 'exit') {
                // Завершаем программу
                echo "Спасибо за использование файлового менеджера. До свидания!\n";
                return;
            } elseif ($selection['action'] === 'select_item') {
                $selectedItem = $selection['item'];
                
                // Если выбрана папка, переходим в неё
                if ($selectedItem['TYPE'] === 'folder') {
                    $currentFolderId = $selectedItem['ID'];
                    $currentFolderName = $selectedItem['NAME'];
                    
                    // Получаем содержимое выбранной папки
                    $folderContents = getFolderContents($currentFolderId);
                    
                    if (!$folderContents || isset($folderContents['error'])) {
                        echo "Ошибка при получении содержимого папки.\n";
                        if ($folderContents && isset($folderContents['error'])) {
                            echo "Ошибка: {$folderContents['error']} - {$folderContents['error_description']}\n";
                        }
                        // Возвращаемся к предыдущей папке
                        break;
                    }
                } else {
                    // Если выбран файл, отображаем информацию о нём
                    echo "\n=== ИНФОРМАЦИЯ О ФАЙЛЕ ===\n";
                    echo "Название: {$selectedItem['NAME']}\n";
                    echo "ID: {$selectedItem['ID']}\n";
                    echo "Тип: {$selectedItem['TYPE']}\n";
                    if (isset($selectedItem['SIZE'])) {
                        echo "Размер: " . formatFileSize($selectedItem['SIZE']) . "\n";
                    }
                    echo "Дата создания: " . formatDate($selectedItem['CREATE_TIME']) . "\n";
                    echo "Дата изменения: " . formatDate($selectedItem['UPDATE_TIME']) . "\n";
                    echo str_repeat("-", 50) . "\n";
                    echo "Нажмите Enter для возврата к содержимому папки...";
                    getUserInput();
                }
            }
        }
    }
}

// Запускаем интерактивный менеджер
runInteractiveExplorer();
?>