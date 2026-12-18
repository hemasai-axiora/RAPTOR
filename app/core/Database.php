<?php
// Raptor CRM Core Database Singleton class using PDO

class Database {
    private static $instance = null;
    private $dbh;
    private $error;

    private function __construct($skipConnect = false) {
        if ($skipConnect) {
            return;
        }

        // Set DSN
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $options = [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_TIMEOUT => 5,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ];

        // Create PDO instance
        try {
            $this->dbh = new PDO($dsn, DB_USER, DB_PASS, $options);
            $this->dbh->exec("SET time_zone = '+05:30'");
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            error_log('Database Connection Error: ' . $this->error);
            http_response_code(503);
            die("Service temporarily unavailable. Please try again shortly.");
        }
    }

    public static function getInstance() {
        if (self::$instance == null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public static function setMockConnection(PDO $pdo): void {
        if (self::$instance == null) {
            self::$instance = new Database(true);
        }
        self::$instance->dbh = $pdo;
    }

    public function getConnection() {
        return $this->dbh;
    }
}
