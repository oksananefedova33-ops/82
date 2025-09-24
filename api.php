<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

$db = dirname(dirname(__DIR__)) . '/data/zerro_blog.db';

if(!file_exists($db)) {
    echo json_encode(['ok' => false, 'error' => 'База данных не найдена']);
    exit;
}

try {
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'Ошибка подключения к БД']);
    exit;
}

$action = $_POST['action'] ?? '';

if ($action === 'search') {
    $url = trim($_POST['url'] ?? '');
    
    if(empty($url)) {
        echo json_encode(['ok' => false, 'error' => 'URL не указан']);
        exit;
    }
    
    // Нормализуем URL для поиска
    $urlVariants = [];
    $urlVariants[] = $url;
    
    // Добавляем варианты с/без www
    if(strpos($url, 'www.') !== false) {
        $urlVariants[] = str_replace('www.', '', $url);
    } else if(strpos($url, '://') !== false) {
        $urlVariants[] = str_replace('://', '://www.', $url);
    }
    
    // Добавляем варианты с/без слэша в конце
    foreach($urlVariants as $variant) {
        if(substr($variant, -1) === '/') {
            $urlVariants[] = substr($variant, 0, -1);
        } else {
            $urlVariants[] = $variant . '/';
        }
    }
    
    // Убираем дубликаты
    $urlVariants = array_unique($urlVariants);
    
    $stmt = $pdo->query("SELECT id, name, data_json FROM pages");
    $totalCount = 0;
    $pageCount = 0;
    $details = [];
    $foundUrls = [];
    
    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $data = json_decode($row['data_json'], true);
        $count = 0;
        
        foreach($data['elements'] ?? [] as $element) {
            if(strtolower($element['type'] ?? '') === 'linkbtn') {
                $elementUrl = $element['url'] ?? '';
                
                // Проверяем все варианты URL
                foreach($urlVariants as $variant) {
                    if($elementUrl === $variant || 
                       stripos($elementUrl, $variant) !== false ||
                       stripos($variant, $elementUrl) !== false) {
                        $count++;
                        $foundUrls[] = $elementUrl; // Сохраняем найденный URL для отладки
                        break; // Выходим из внутреннего цикла
                    }
                }
            }
        }
        
        if($count > 0) {
            $totalCount += $count;
            $pageCount++;
            $details[] = [
                'page_id' => $row['id'],
                'page_name' => $row['name'],
                'count' => $count
            ];
        }
    }
    
    echo json_encode([
        'ok' => true,
        'count' => $totalCount,
        'pages' => $pageCount,
        'details' => $details,
        'searched_variants' => $urlVariants, // Для отладки
        'found_urls' => array_unique($foundUrls) // Для отладки
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'replace') {
    $findUrl = trim($_POST['find'] ?? '');
    $replaceUrl = trim($_POST['replace'] ?? '');
    $currentPageId = (int)($_POST['current_page'] ?? 0);
    
    if(empty($findUrl) || empty($replaceUrl)) {
        echo json_encode(['ok' => false, 'error' => 'URL не указаны']);
        exit;
    }
    
    // Создаем варианты URL для поиска
    $urlVariants = [];
    $urlVariants[] = $findUrl;
    
    if(strpos($findUrl, 'www.') !== false) {
        $urlVariants[] = str_replace('www.', '', $findUrl);
    } else if(strpos($findUrl, '://') !== false) {
        $urlVariants[] = str_replace('://', '://www.', $findUrl);
    }
    
    foreach($urlVariants as $variant) {
        if(substr($variant, -1) === '/') {
            $urlVariants[] = substr($variant, 0, -1);
        } else {
            $urlVariants[] = $variant . '/';
        }
    }
    
    $urlVariants = array_unique($urlVariants);
    
    $replaced = 0;
    $currentPageAffected = false;
    
    $pdo->beginTransaction();
    
    try {
        $stmt = $pdo->query("SELECT id, data_json FROM pages");
        
        while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $data = json_decode($row['data_json'], true);
            $changed = false;
            
            // ВАЖНОЕ ИЗМЕНЕНИЕ: используем индексный доступ вместо foreach со ссылкой
            for($i = 0; $i < count($data['elements'] ?? []); $i++) {
                if(strtolower($data['elements'][$i]['type'] ?? '') === 'linkbtn') {
                    // Проверяем все варианты URL
                    foreach($urlVariants as $variant) {
                        if(($data['elements'][$i]['url'] ?? '') === $variant) {
                            $data['elements'][$i]['url'] = $replaceUrl;
                            $replaced++;
                            $changed = true;
                            
                            if($row['id'] == $currentPageId) {
                                $currentPageAffected = true;
                            }
                            break; // Выходим из внутреннего цикла
                        }
                    }
                }
            }
            
            if($changed) {
                // ВАЖНОЕ ИЗМЕНЕНИЕ: используем именованные параметры и правильные флаги JSON
                $updateStmt = $pdo->prepare("UPDATE pages SET data_json = :json WHERE id = :id");
                $updateStmt->execute([
                    ':json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':id' => $row['id']
                ]);
            }
        }
        
        $pdo->commit();
        
        echo json_encode([
            'ok' => true,
            'replaced' => $replaced,
            'current_page_affected' => $currentPageAffected
        ], JSON_UNESCAPED_UNICODE);
    } catch(Exception $e) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => 'Ошибка замены: ' . $e->getMessage()]);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Неизвестное действие']);