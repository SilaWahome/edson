<?php
$src = "C:/Users/HP/.gemini/antigravity/brain/8e220b86-d0fb-4c66-8969-ab46165e72f8/.user_uploaded/media_1794559132210_c722efdc.png";
$targetDir = __DIR__ . '/frontend';
if (!is_dir($targetDir)) {
    mkdir($targetDir, 0777, true);
}
if (file_exists($src)) {
    copy($src, $targetDir . '/logo.png');
    copy($src, __DIR__ . '/logo.png');
    echo "Logo successfully copied to frontend/logo.png and root logo.png";
} else {
    echo "Source logo file not found.";
}

