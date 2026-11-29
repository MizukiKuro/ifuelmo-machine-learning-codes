<?php
// File: config.php

// ThingSpeak Data Channel Configuration
define('CHANNEL_ID', '3564649');
define('READ_API_KEY', 'BGKL49J9WE7K8B4S');
define('WRITE_API_KEY', '2K08O2XAUUYXU5W8'); // Kept just in case your ESP32 uses it

// ThingSpeak Command / Control Channel Configuration (remote Wi-Fi reset)
define('CONTROL_CHANNEL_ID', '3564676');
define('CONTROL_READ_API_KEY', '5GPG6HX7I2JOGVBA');
define('CONTROL_WRITE_API_KEY', 'ANKS7C3JHHUX7ZJO');

// Which field is carrying the Fuel Percentage? (field1, field2, etc.)
define('FUEL_FIELD', 'field1');

// Render FastAPI ML Service Configuration
// Paste your Render URL (no trailing slash, e.g. https://ifuelmo-ml-api.onrender.com)
define('ML_API_URL', 'https://ifuelmo-ml-api.onrender.com');
define('ML_API_KEY', 'ifuelmo0129');
?>