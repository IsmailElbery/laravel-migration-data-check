CREATE TABLE users (
    id BIGINT UNSIGNED PRIMARY KEY,
    email VARCHAR(191) NULL,
    phone VARCHAR(30) NULL COMMENT 'E.164 without plus sign',
    nickname VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO users (id, email, phone, nickname) VALUES
    (1, 'dev@example.test', '111', 'short'),
    (2, 'DEV@example.test', NULL,  'a-nickname-that-is-longer-than-twenty'),
    (3, NULL,               '333', NULL),
    (4, NULL,               '444', 'ok');
