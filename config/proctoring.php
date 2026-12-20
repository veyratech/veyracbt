<?php
/**
 * Proctoring / exam-engine config.
 * Centralizes limits used by student/api-save.php.
 */
return [
    'webcam' => [
        'max_frame_size' => 300 * 1024,      // 300 KB per frame
        'min_frame_size' => 1024,             // 1 KB minimum
        'max_total_size' => 50 * 1024 * 1024, // 50 MB total per session
    ],
    'video' => [
        'max_chunk_size' => 5 * 1024 * 1024,  // 5 MB per chunk
        'max_total_size' => 500 * 1024 * 1024, // 500 MB total per session
        'min_chunk_interval' => 5,             // seconds
        'valid_mimes' => ['video/webm', 'video/mp4', 'video/x-matroska'],
    ],
    // Rate limits: presence of key enables limiting for that action.
    // NOTE: api-save.php currently uses Helper::loginRateStatus/Fail (5 attempts / 15 min lockout).
    // Keep save_answer/heartbeat generous by NOT listing them here, or accept the lockout.
    'rate_limits' => [
        'webcam_status' => ['max' => 60,  'window' => 900],
        'upload_webcam' => ['max' => 120, 'window' => 900],
        'upload_video_chunk' => ['max' => 300, 'window' => 900],
        'log_violation' => ['max' => 60,  'window' => 900],
    ],
];
