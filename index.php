<?php
// PHP Backend Code
session_start();

// Initialize SQLite database
class LostFoundDB extends SQLite3 {
    function __construct() {
        $this->open('lost_found.db');
        $this->exec('CREATE TABLE IF NOT EXISTS items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            item_name TEXT NOT NULL,
            description TEXT,
            color TEXT,
            model TEXT,
            contact TEXT NOT NULL,
            location TEXT NOT NULL,
            image_path TEXT,
            date_added DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
    }
}

$db = new LostFoundDB();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['report_type'])) {
        $type = $_POST['report_type'];
        $item_name = $_POST['item_name'];
        $description = $_POST['description'];
        $color = $_POST['color'];
        $model = $_POST['model'];
        $contact = $_POST['contact'];
        $location = $_POST['location'];
        
        // Handle image upload
        $image_path = null;
        if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $file_extension = pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
            $file_name = uniqid() . '.' . $file_extension;
            $image_path = $upload_dir . $file_name;
            
            move_uploaded_file($_FILES['image']['tmp_name'], $image_path);
        }
        
        // Insert into database
        $stmt = $db->prepare('INSERT INTO items (type, item_name, description, color, model, contact, location, image_path) 
                             VALUES (:type, :item_name, :description, :color, :model, :contact, :location, :image_path)');
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        $stmt->bindValue(':item_name', $item_name, SQLITE3_TEXT);
        $stmt->bindValue(':description', $description, SQLITE3_TEXT);
        $stmt->bindValue(':color', $color, SQLITE3_TEXT);
        $stmt->bindValue(':model', $model, SQLITE3_TEXT);
        $stmt->bindValue(':contact', $contact, SQLITE3_TEXT);
        $stmt->bindValue(':location', $location, SQLITE3_TEXT);
        $stmt->bindValue(':image_path', $image_path, SQLITE3_TEXT);
        $stmt->execute();
        
        $_SESSION['success'] = "Report submitted successfully!";
        header("Location: {$_SERVER['PHP_SELF']}");
        exit();
    }
}

// Function to calculate Levenshtein distance
function levenshteinDistance($s1, $s2) {
    $s1 = strtolower($s1);
    $s2 = strtolower($s2);
    $len1 = strlen($s1);
    $len2 = strlen($s2);
    
    if ($len1 == 0) return $len2;
    if ($len2 == 0) return $len1;
    
    $matrix = array();
    for ($i = 0; $i <= $len1; $i++) {
        $matrix[$i] = array();
        $matrix[$i][0] = $i;
    }
    for ($j = 0; $j <= $len2; $j++) {
        $matrix[0][$j] = $j;
    }
    
    for ($i = 1; $i <= $len1; $i++) {
        for ($j = 1; $j <= $len2; $j++) {
            $cost = ($s1[$i-1] == $s2[$j-1]) ? 0 : 1;
            $matrix[$i][$j] = min(
                $matrix[$i-1][$j] + 1,
                $matrix[$i][$j-1] + 1,
                $matrix[$i-1][$j-1] + $cost
            );
        }
    }
    
    return $matrix[$len1][$len2];
}

// Function to find matches
function findMatches($db, $current_id, $current_type, $item_name, $location, $date_added) {
    $opposite_type = ($current_type == 'lost') ? 'found' : 'lost';
    
    $stmt = $db->prepare("SELECT * FROM items WHERE type = :type AND id != :id");
    $stmt->bindValue(':type', $opposite_type, SQLITE3_TEXT);
    $stmt->bindValue(':id', $current_id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    
    $matches = array();
    
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $score = 0;
        
        // Title similarity using Levenshtein distance
        $title_distance = levenshteinDistance($item_name, $row['item_name']);
        $max_length = max(strlen($item_name), strlen($row['item_name']));
        $title_similarity = $max_length > 0 ? (1 - $title_distance / $max_length) * 30 : 0;
        $score += $title_similarity;
        
        // Location match (check for overlapping words)
        $current_location_words = explode(' ', strtolower($location));
        $other_location_words = explode(' ', strtolower($row['location']));
        $common_words = array_intersect($current_location_words, $other_location_words);
        
        if (count($common_words) > 0) {
            $score += 20;
        }
        
        // Date proximity
        $current_date = new DateTime($date_added);
        $other_date = new DateTime($row['date_added']);
        $date_diff = $current_date->diff($other_date)->days;
        
        if ($date_diff <= 3) {
            $score += 20;
        } elseif ($date_diff <= 7) {
            $score += 10;
        }
        
        if ($score >= 20) {
            $row['match_score'] = round($score);
            $matches[] = $row;
        }
    }
    
    // Sort by match score (descending)
    usort($matches, function($a, $b) {
        return $b['match_score'] - $a['match_score'];
    });
    
    return $matches;
}

// Handle AJAX request for matches
if (isset($_GET['get_matches'])) {
    $item_id = $_GET['item_id'];
    $type = $_GET['type'];
    
    // Get the current item details
    $stmt = $db->prepare("SELECT * FROM items WHERE id = :id");
    $stmt->bindValue(':id', $item_id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $current_item = $result->fetchArray(SQLITE3_ASSOC);
    
    if ($current_item) {
        $matches = findMatches($db, $item_id, $type, $current_item['item_name'], $current_item['location'], $current_item['date_added']);
        
        if (count($matches) > 0) {
            foreach ($matches as $match) {
                echo '<div class="item-card">';
                echo '<div class="item-image">';
                if ($match['image_path']) {
                    echo '<img src="' . $match['image_path'] . '" alt="' . htmlspecialchars($match['item_name']) . '">';
                } else {
                    echo '<img src="data:image/svg+xml;charset=UTF-8,%3Csvg%20width%3D%22250%22%20height%3D%22150%22%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20250%20150%22%20preserveAspectRatio%3D%22none%22%3E%3Cdefs%3E%3Cstyle%20type%3D%22text%2Fcss%22%3E%23holder_17e4bce8911%20text%20%7B%20fill%3A%23eceeef%3Bfont-weight%3Abold%3Bfont-family%3AArial%2C%20Helvetica%2C%20Open%20Sans%2C%20sans-serif%2C%20monospace%3Bfont-size%3A13pt%20%7D%20%3C%2Fstyle%3E%3C%2Fdefs%3E%3Cg%20id%3D%22holder_17e4bce8911%22%3E%3Crect%20width%3D%22250%22%20height%3D%22150%22%20fill%3D%22%2355595c%22%3E%3C%2Frect%3E%3Cg%3E%3Ctext%20x%3D%2290%22%20y%3D%2280%22%3ENo%20Image%3C%2Ftext%3E%3C%2Fg%3E%3C%2Fg%3E%3C%2Fsvg%3E" alt="No image available">';
                }
                echo '</div>';
                echo '<div class="item-content">';
                echo '<h3 class="item-title">' . htmlspecialchars($match['item_name']) . ' <span class="match-score">' . $match['match_score'] . '% match</span></h3>';
                echo '<p class="item-description">' . htmlspecialchars($match['description']) . '</p>';
                echo '<div class="item-meta">';
                echo '<span><i class="fas fa-map-marker-alt"></i> ' . htmlspecialchars($match['location']) . '</span>';
                echo '<span class="item-type type-' . $match['type'] . '">' . ucfirst($match['type']) . '</span>';
                echo '</div>';
                echo '<div class="item-actions">';
                echo '<button class="btn btn-sm btn-contact" onclick="showContact(\'' . htmlspecialchars($match['contact']) . '\')">';
                echo '<i class="fas fa-phone"></i> Contact';
                echo '</button>';
                echo '</div>';
                echo '</div>';
                echo '</div>';
            }
        } else {
            echo '<p>No matches found for this item.</p>';
        }
    }
    exit();
}

// Get all items for display
$lost_items = $db->query("SELECT * FROM items WHERE type = 'lost' ORDER BY date_added DESC");
$found_items = $db->query("SELECT * FROM items WHERE type = 'found' ORDER BY date_added DESC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lost & Found Connect</title>
    <style>
        :root {
            --primary: #4361ee;
            --primary-light: #4895ef;
            --secondary: #3a0ca3;
            --accent: #f72585;
            --success: #4cc9f0;
            --warning: #f9c74f;
            --light: #f8f9fa;
            --dark: #212529;
            --gray: #6c757d;
            --bg-gradient: linear-gradient(120deg, #fdfbfb 0%, #ebedee 100%);
            --card-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);
            --hover-shadow: 0 15px 35px rgba(0, 0, 0, 0.12);
        }
        
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Poppins', sans-serif;
        }
        
        body {
            background: var(--bg-gradient);
            color: var(--dark);
            line-height: 1.6;
            min-height: 100vh;
        }
        
        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
        }
        
        header {
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: white;
            padding: 1.2rem 0;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            margin-bottom: 40px;
            position: relative;
            overflow: hidden;
        }
        
        header::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -10%;
            width: 300px;
            height: 300px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
        }
        
        header::after {
            content: '';
            position: absolute;
            bottom: -60%;
            left: -5%;
            width: 250px;
            height: 250px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.08);
        }
        
        nav {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 20px;
            position: relative;
            z-index: 1;
        }
        
        .logo {
            font-size: 2rem;
            font-weight: 800;
            display: flex;
            align-items: center;
            letter-spacing: 0.5px;
        }
        
        .logo i {
            margin-right: 12px;
            font-size: 2.2rem;
        }
        
        .hero {
            text-align: center;
            margin-bottom: 40px;
            padding: 30px 20px;
            border-radius: 16px;
            background: linear-gradient(135deg, rgba(67, 97, 238, 0.05) 0%, rgba(58, 12, 163, 0.05) 100%);
        }
        
        .hero h1 {
            font-size: 2.5rem;
            margin-bottom: 15px;
            color: var(--secondary);
            font-weight: 700;
        }
        
        .hero p {
            font-size: 1.2rem;
            color: var(--gray);
            max-width: 700px;
            margin: 0 auto;
        }
        
        .tabs {
            display: flex;
            justify-content: center;
            margin-bottom: 40px;
            gap: 15px;
        }
        
        .tab-btn {
            padding: 14px 35px;
            background: white;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: var(--card-shadow);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .tab-btn.active {
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: white;
            transform: translateY(-5px);
            box-shadow: 0 10px 20px rgba(67, 97, 238, 0.3);
        }
        
        .tab-btn:hover:not(.active) {
            transform: translateY(-3px);
            box-shadow: 0 8px 15px rgba(0, 0, 0, 0.1);
        }
        
        .form-container {
            background: white;
            padding: 35px;
            border-radius: 18px;
            box-shadow: var(--card-shadow);
            margin-bottom: 50px;
            transition: all 0.3s ease;
        }
        
        .form-container:hover {
            box-shadow: var(--hover-shadow);
        }
        
        .form-title {
            text-align: center;
            margin-bottom: 30px;
            color: var(--primary);
            font-size: 1.8rem;
            font-weight: 700;
            position: relative;
            padding-bottom: 15px;
        }
        
        .form-title::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 50%;
            transform: translateX(-50%);
            width: 60px;
            height: 4px;
            background: linear-gradient(to right, var(--primary-light), var(--accent));
            border-radius: 2px;
        }
        
        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
        }
        
        .form-group {
            margin-bottom: 25px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 10px;
            font-weight: 500;
            color: var(--dark);
            font-size: 1.05rem;
        }
        
        .form-control {
            width: 100%;
            padding: 14px 18px;
            border: 2px solid #e6e6e6;
            border-radius: 10px;
            font-size: 1rem;
            transition: all 0.3s ease;
        }
        
        .form-control:focus {
            border-color: var(--primary);
            outline: none;
            box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.15);
        }
        
        .btn {
            padding: 14px 30px;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            font-size: 1.05rem;
            font-weight: 600;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: white;
            box-shadow: 0 5px 15px rgba(67, 97, 238, 0.3);
        }
        
        .btn-primary:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px rgba(67, 97, 238, 0.4);
        }
        
        .items-container {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 30px;
        }
        
        .item-card {
            background: white;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: var(--card-shadow);
            transition: all 0.3s ease;
            position: relative;
        }
        
        .item-card:hover {
            transform: translateY(-8px);
            box-shadow: var(--hover-shadow);
        }
        
        .item-image {
            height: 200px;
            overflow: hidden;
            position: relative;
        }
        
        .item-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.5s ease;
        }
        
        .item-card:hover .item-image img {
            transform: scale(1.1);
        }
        
        .item-content {
            padding: 22px;
        }
        
        .item-title {
            font-size: 1.25rem;
            font-weight: 700;
            margin-bottom: 12px;
            color: var(--dark);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .item-description {
            color: var(--gray);
            margin-bottom: 18px;
            line-height: 1.5;
        }
        
        .item-meta {
            display: flex;
            justify-content: space-between;
            margin-top: 18px;
            font-size: 0.9rem;
            align-items: center;
        }
        
        .item-type {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .type-lost {
            background-color: #ffe6e6;
            color: #d00000;
        }
        
        .type-found {
            background-color: #e6f4ff;
            color: #006ad0;
        }
        
        .item-actions {
            display: flex;
            gap: 12px;
            margin-top: 20px;
        }
        
        .btn-sm {
            padding: 8px 16px;
            font-size: 0.9rem;
            border-radius: 8px;
        }
        
        .btn-contact {
            background: linear-gradient(135deg, #51cf66, #40c057);
            color: white;
            box-shadow: 0 3px 10px rgba(76, 201, 240, 0.3);
        }
        
        .btn-contact:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(76, 201, 240, 0.4);
        }
        
        .btn-match {
            background: linear-gradient(135deg, #ff9a9e, #fad0c4);
            color: white;
            box-shadow: 0 3px 10px rgba(255, 154, 158, 0.3);
        }
        
        .btn-match:hover {
            background: linear-gradient(135deg, #ff9a9e, #fbc2eb);
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(255, 154, 158, 0.4);
        }
        
        .section-title {
            text-align: center;
            margin: 50px 0 35px;
            color: var(--secondary);
            font-size: 2.2rem;
            font-weight: 700;
            position: relative;
            padding-bottom: 15px;
        }
        
        .section-title::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 50%;
            transform: translateX(-50%);
            width: 80px;
            height: 4px;
            background: linear-gradient(to right, var(--primary-light), var(--accent));
            border-radius: 2px;
        }
        
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            z-index: 1000;
            overflow-y: auto;
            backdrop-filter: blur(5px);
        }
        
        .modal-content {
            background-color: white;
            margin: 60px auto;
            padding: 35px;
            border-radius: 18px;
            width: 90%;
            max-width: 850px;
            position: relative;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.25);
            animation: modalFadeIn 0.4s ease;
        }
        
        @keyframes modalFadeIn {
            from {
                opacity: 0;
                transform: translateY(-30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .close-modal {
            position: absolute;
            top: 20px;
            right: 20px;
            font-size: 1.8rem;
            cursor: pointer;
            color: var(--gray);
            transition: color 0.3s ease;
        }
        
        .close-modal:hover {
            color: var(--accent);
        }
        
        .matches-container {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 25px;
            margin-top: 25px;
        }
        
        .match-score {
            display: inline-block;
            padding: 5px 12px;
            background: linear-gradient(135deg, #ff9a9e, #fad0c4);
            color: white;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        footer {
            text-align: center;
            padding: 40px 0;
            margin-top: 80px;
            color: var(--gray);
            border-top: 1px solid rgba(0, 0, 0, 0.1);
        }
        
        .alert {
            padding: 16px 20px;
            border-radius: 12px;
            margin-bottom: 25px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .alert-success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .alert-error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: var(--gray);
        }
        
        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            color: #ced4da;
        }
        
        .empty-state h3 {
            font-size: 1.5rem;
            margin-bottom: 10px;
            color: var(--dark);
        }
        
        @media (max-width: 768px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
            
            .items-container {
                grid-template-columns: 1fr;
            }
            
            .tabs {
                flex-direction: column;
                align-items: center;
            }
            
            .tab-btn {
                width: 250px;
            }
            
            .hero h1 {
                font-size: 2rem;
            }
            
            .hero p {
                font-size: 1.1rem;
            }
            
            .section-title {
                font-size: 1.8rem;
            }
        }
    </style>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <header>
        <nav>
            <div class="logo">
                <i class="fas fa-search-location"></i>
                Lost & Found Connect
            </div>
        </nav>
    </header>

    <div class="container">
        <div class="hero">
            <h1>Reuniting Lost Items With Their Owners</h1>
            <p>Report lost items or found properties and let our smart matching system help make connections</p>
        </div>
        
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
            </div>
        <?php endif; ?>
        
        <div class="tabs">
            <button class="tab-btn active" onclick="showForm('lost')">
                <i class="fas fa-exclamation-circle"></i> Report Lost Item
            </button>
            <button class="tab-btn" onclick="showForm('found')">
                <i class="fas fa-check-circle"></i> Report Found Item
            </button>
        </div>

        <div class="form-container" id="lostForm">
            <h2 class="form-title">Report a Lost Item</h2>
            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="report_type" value="lost">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="lostItemName"><i class="fas fa-tag"></i> Item Name *</label>
                        <input type="text" id="lostItemName" name="item_name" class="form-control" placeholder="e.g. iPhone 12, Wallet, Keys" required>
                    </div>
                    <div class="form-group">
                        <label for="lostColor"><i class="fas fa-palette"></i> Color</label>
                        <input type="text" id="lostColor" name="color" class="form-control" placeholder="e.g. Black, Red, Blue">
                    </div>
                    <div class="form-group">
                        <label for="lostDescription"><i class="fas fa-align-left"></i> Description *</label>
                        <textarea id="lostDescription" name="description" class="form-control" rows="3" placeholder="Describe your item in detail" required></textarea>
                    </div>
                    <div class="form-group">
                        <label for="lostModel"><i class="fas fa-microchip"></i> Model/Brand</label>
                        <input type="text" id="lostModel" name="model" class="form-control" placeholder="e.g. Samsung Galaxy, Nike, Apple">
                    </div>
                    <div class="form-group">
                        <label for="lostContact"><i class="fas fa-phone"></i> Contact Number *</label>
                        <input type="tel" id="lostContact" name="contact" class="form-control" placeholder="Your phone number" required>
                    </div>
                    <div class="form-group">
                        <label for="lostLocation"><i class="fas fa-map-marker-alt"></i> Place Where Lost *</label>
                        <input type="text" id="lostLocation" name="location" class="form-control" placeholder="Where did you lose it?" required>
                    </div>
                </div>
                <div class="form-group">
                    <label for="lostImage"><i class="fas fa-camera"></i> Upload Image (PNG/JPG)</label>
                    <input type="file" id="lostImage" name="image" accept=".jpg,.jpeg,.png" class="form-control">
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-paper-plane"></i> Submit Report
                </button>
            </form>
        </div>

        <div class="form-container" id="foundForm" style="display: none;">
            <h2 class="form-title">Report a Found Item</h2>
            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="report_type" value="found">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="foundItemName"><i class="fas fa-tag"></i> Item Name *</label>
                        <input type="text" id="foundItemName" name="item_name" class="form-control" placeholder="e.g. iPhone 12, Wallet, Keys" required>
                    </div>
                    <div class="form-group">
                        <label for="foundColor"><i class="fas fa-palette"></i> Color</label>
                        <input type="text" id="foundColor" name="color" class="form-control" placeholder="e.g. Black, Red, Blue">
                    </div>
                    <div class="form-group">
                        <label for="foundDescription"><i class="fas fa-align-left"></i> Description *</label>
                        <textarea id="foundDescription" name="description" class="form-control" rows="3" placeholder="Describe the item you found" required></textarea>
                    </div>
                    <div class="form-group">
                        <label for="foundModel"><i class="fas fa-microchip"></i> Model/Brand</label>
                        <input type="text" id="foundModel" name="model" class="form-control" placeholder="e.g. Samsung Galaxy, Nike, Apple">
                    </div>
                    <div class="form-group">
                        <label for="foundContact"><i class="fas fa-phone"></i> Contact Number *</label>
                        <input type="tel" id="foundContact" name="contact" class="form-control" placeholder="Your phone number" required>
                    </div>
                    <div class="form-group">
                        <label for="foundLocation"><i class="fas fa-map-marker-alt"></i> Place Where Found *</label>
                        <input type="text" id="foundLocation" name="location" class="form-control" placeholder="Where did you find it?" required>
                    </div>
                </div>
                <div class="form-group">
                    <label for="foundImage"><i class="fas fa-camera"></i> Upload Image (PNG/JPG)</label>
                    <input type="file" id="foundImage" name="image" accept=".jpg,.jpeg,.png" class="form-control">
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-paper-plane"></i> Submit Report
                </button>
            </form>
        </div>

        <h2 class="section-title">Recently Found Items</h2>
        <div class="items-container">
            <?php 
            if ($found_items) {
                $found_count = 0;
                while ($found = $found_items->fetchArray(SQLITE3_ASSOC)): 
                    $found_count++;
            ?>
                <div class="item-card">
                    <div class="item-image">
                        <?php if ($found['image_path']): ?>
                            <img src="<?php echo $found['image_path']; ?>" alt="<?php echo htmlspecialchars($found['item_name']); ?>">
                        <?php else: ?>
                            <img src="data:image/svg+xml;charset=UTF-8,%3Csvg%20width%3D%22300%22%20height%3D%22200%22%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20300%20200%22%20preserveAspectRatio%3D%22none%22%3E%3Cdefs%3E%3Cstyle%20type%3D%22text%2Fcss%22%3E%23holder_17e4bce8911%20text%20%7B%20fill%3A%23eceeef%3Bfont-weight%3Abold%3Bfont-family%3AArial%2C%20Helvetica%2C%20Open%20Sans%2C%20sans-serif%2C%20monospace%3Bfont-size%3A15pt%20%7D%20%3C%2Fstyle%3E%3C%2Fdefs%3E%3Cg%20id%3D%22holder_17e4bce8911%22%3E%3Crect%20width%3D%22300%22%20height%3D%22200%22%20fill%3D%22%2355595c%22%3E%3C%2Frect%3E%3Cg%3E%3Ctext%20x%3D%22110%22%20y%3D%2210%22%3ENo%20Image%3C%2Ftext%3E%3C%2Fg%3E%3C%2Fg%3E%3C%2Fsvg%3E" alt="No image available">
                        <?php endif; ?>
                    </div>
                    <div class="item-content">
                        <h3 class="item-title"><?php echo htmlspecialchars($found['item_name']); ?></h3>
                        <p class="item-description"><?php echo htmlspecialchars($found['description']); ?></p>
                        <div class="item-meta">
                            <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($found['location']); ?></span>
                            <span class="item-type type-found">Found</span>
                        </div>
                        <div class="item-actions">
                            <button class="btn btn-sm btn-contact" onclick="showContact('<?php echo htmlspecialchars($found['contact']); ?>')">
                                <i class="fas fa-phone"></i> Contact
                            </button>
                            <button class="btn btn-sm btn-match" onclick="showMatches(<?php echo $found['id']; ?>, 'found')">
                                <i class="fas fa-link"></i> Find Matches
                            </button>
                        </div>
                    </div>
                </div>
            <?php 
                endwhile;
                if ($found_count == 0) {
                    echo '<div class="empty-state">';
                    echo '<i class="fas fa-search"></i>';
                    echo '<h3>No found items yet</h3>';
                    echo '<p>Be the first to report a found item</p>';
                    echo '</div>';
                }
            } else {
                echo '<div class="empty-state">';
                echo '<i class="fas fa-search"></i>';
                echo '<h3>No found items yet</h3>';
                echo '<p>Be the first to report a found item</p>';
                echo '</div>';
            }
            ?>
        </div>

        <h2 class="section-title">Recently Lost Items</h2>
        <div class="items-container">
            <?php 
            if ($lost_items) {
                $lost_count = 0;
                while ($lost = $lost_items->fetchArray(SQLITE3_ASSOC)): 
                    $lost_count++;
            ?>
                <div class="item-card">
                    <div class="item-image">
                        <?php if ($lost['image_path']): ?>
                            <img src="<?php echo $lost['image_path']; ?>" alt="<?php echo htmlspecialchars($lost['item_name']); ?>">
                        <?php else: ?>
                            <img src="data:image/svg+xml;charset=UTF-8,%3Csvg%20width%3D%22300%22%20height%3D%22200%22%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20300%20200%22%20preserveAspectRatio%3D%22none%22%3E%3Cdefs%3E%3Cstyle%20type%3D%22text%2Fcss%22%3E%23holder_17e4bce8911%20text%20%7B%20fill%3A%23eceeef%3Bfont-weight%3Abold%3Bfont-family%3AArial%2C%20Helvetica%2C%20Open%20Sans%2C%20sans-serif%2C%20monospace%3Bfont-size%3A15pt%20%7D%20%3C%2Fstyle%3E%3C%2Fdefs%3E%3Cg%20id%3D%22holder_17e4bce8911%22%3E%3Crect%20width%3D%22300%22%20height%3D%22200%22%20fill%3D%22%2355595c%22%3E%3C%2Frect%3E%3Cg%3E%3Ctext%20x%3D%22110%22%20y%3D%2210%22%3ENo%20Image%3C%2Ftext%3E%3C%2Fg%3E%3C%2Fg%3E%3C%2Fsvg%3E" alt="No image available">
                        <?php endif; ?>
                    </div>
                    <div class="item-content">
                        <h3 class="item-title"><?php echo htmlspecialchars($lost['item_name']); ?></h3>
                        <p class="item-description"><?php echo htmlspecialchars($lost['description']); ?></p>
                        <div class="item-meta">
                            <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($lost['location']); ?></span>
                            <span class="item-type type-lost">Lost</span>
                        </div>
                        <div class="item-actions">
                            <button class="btn btn-sm btn-contact" onclick="showContact('<?php echo htmlspecialchars($lost['contact']); ?>')">
                                <i class="fas fa-phone"></i> Contact
                            </button>
                            <button class="btn btn-sm btn-match" onclick="showMatches(<?php echo $lost['id']; ?>, 'lost')">
                                <i class="fas fa-link"></i> Find Matches
                            </button>
                        </div>
                    </div>
                </div>
            <?php 
                endwhile;
                if ($lost_count == 0) {
                    echo '<div class="empty-state">';
                    echo '<i class="fas fa-question-circle"></i>';
                    echo '<h3>No lost items yet</h3>';
                    echo '<p>Report a lost item to get started</p>';
                    echo '</div>';
                }
            } else {
                echo '<div class="empty-state">';
                echo '<i class="fas fa-question-circle"></i>';
                echo '<h3>No lost items yet</h3>';
                echo '<p>Report a lost item to get started</p>';
                echo '</div>';
            }
            ?>
        </div>
    </div>

    <!-- Modal for showing contact information -->
    <div id="contactModal" class="modal">
        <div class="modal-content">
            <span class="close-modal" onclick="closeModal('contactModal')">&times;</span>
            <h2>Contact Information</h2>
            <p id="contactInfo" style="font-size: 1.2rem; margin: 20px 0; padding: 15px; background: #f8f9fa; border-radius: 8px;"></p>
        </div>
    </div>

    <!-- Modal for showing matches -->
    <div id="matchesModal" class="modal">
        <div class="modal-content">
            <span class="close-modal" onclick="closeModal('matchesModal')">&times;</span>
            <h2>Possible Matches</h2>
            <div id="matchesList" class="matches-container">
                <!-- Matches will be loaded here via AJAX -->
            </div>
        </div>
    </div>

    <footer>
        <p>Lost & Found Connect &copy; 2023. All rights reserved.</p>
    </footer>

    <script>
        function showForm(type) {
            document.getElementById('lostForm').style.display = type === 'lost' ? 'block' : 'none';
            document.getElementById('foundForm').style.display = type === 'found' ? 'block' : 'none';
            
            // Update active tab
            const tabs = document.querySelectorAll('.tab-btn');
            tabs.forEach(tab => tab.classList.remove('active'));
            event.currentTarget.classList.add('active');
        }
        
        function showContact(contact) {
            document.getElementById('contactInfo').textContent = contact;
            document.getElementById('contactModal').style.display = 'block';
        }
        
        function showMatches(itemId, type) {
            // AJAX call to fetch matches
            const xhr = new XMLHttpRequest();
            xhr.open('GET', `<?php echo $_SERVER['PHP_SELF']; ?>?get_matches=1&item_id=${itemId}&type=${type}`, true);
            xhr.onload = function() {
                if (this.status === 200) {
                    document.getElementById('matchesList').innerHTML = this.responseText;
                    document.getElementById('matchesModal').style.display = 'block';
                }
            };
            xhr.send();
        }
        
        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }
        
        // Close modal when clicking outside of it
        window.onclick = function(event) {
            const modals = document.getElementsByClassName('modal');
            for (let i = 0; i < modals.length; i++) {
                if (event.target === modals[i]) {
                    modals[i].style.display = 'none';
                }
            }
        };
        
        // Show success message if exists
        <?php if (isset($_SESSION['success'])): ?>
            setTimeout(function() {
                alert('<?php echo $_SESSION['success']; ?>');
            }, 500);
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>
    </script>
</body>
</html>