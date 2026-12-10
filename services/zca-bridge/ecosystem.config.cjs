/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình PM2 chạy nền 24/7 cho dịch vụ `zca-bridge`.
 * =====================================================================
 *
 * Dùng trên VPS/Production chạy 1 instance duy nhất (`instances: 1`) vì mỗi
 * tài khoản Zalo cá nhân chỉ được phép giữ 1 WebSocket listener tại một thời điểm.
 * =====================================================================
 */
module.exports = {
  apps: [
    {
      name: 'omni-inbox-zca-bridge',
      script: './src/server.js',
      cwd: __dirname,
      instances: 1,
      exec_mode: 'fork',
      autorestart: true,
      watch: false,
      max_memory_restart: '512M',
      env: {
        NODE_ENV: 'production',
      },
    },
  ],
}
