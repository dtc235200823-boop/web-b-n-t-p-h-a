# Sóng Shop

MVP website thương mại điện tử bằng PHP, MySQL, HTML/CSS và Bootstrap. Có trang chủ, tìm kiếm/lọc và chi tiết sản phẩm, giỏ hàng, đăng ký/đăng nhập, đặt hàng, lịch sử/hủy đơn và trang quản trị sản phẩm, danh mục, khách hàng, đơn hàng.

## Chạy trên máy cá nhân

Yêu cầu PHP 8.1+ (PDO MySQL) và MySQL 8+.

1. Chạy `database.sql` bằng MySQL Workbench.
2. Cấu hình các biến môi trường (mặc định host `127.0.0.1`, DB `cloudshop`, user `root`, mật khẩu rỗng):
   - `DB_HOST`, `DB_PORT` (mặc định `3306`), `DB_NAME`, `DB_USER`, `DB_PASS`
   - `DB_SSL_CA` (không bắt buộc; đường dẫn CA certificate nếu nhà cung cấp MySQL yêu cầu)
3. Chạy `php -S 127.0.0.1:8000` rồi mở `http://127.0.0.1:8000`.
4. Đăng ký tài khoản đầu tiên, sau đó cấp quyền admin bằng MySQL:

   ```sql
   UPDATE users SET role = 'admin' WHERE email = 'email-cua-ban@example.com';
   ```

Tài khoản admin được khởi tạo tự động khi ứng dụng kết nối database. Email admin và tên database `cloudshop` được giữ nguyên để tương thích với cấu hình hiện tại:

- Email: `admin@cloudshop.local`
- Mật khẩu: `anhemmot`

## Đưa code lên GitHub (Windows PowerShell)

Tạo một repository **trống** trên GitHub (không khởi tạo README/license), sau đó chạy tại thư mục dự án:

```powershell
cd "D:\CNTT K22B\dien toan dam may"
git init
git add .
git commit -m "Initial Song Shop"
git branch -M main
git remote add origin https://github.com/<ten-tai-khoan>/<ten-repository>.git
git push -u origin main
```

Thay URL `origin` bằng URL repository của bạn. Không đưa mật khẩu database, file `.env` hay secret vào GitHub.

## Triển khai lên Render

Render chạy ứng dụng PHP này bằng Dockerfile. Cần có một **MySQL database bên ngoài Render** (Render không cung cấp MySQL managed database). Có thể dùng MySQL từ nhà cung cấp cloud như Aiven hoặc AWS RDS; lưu ý gói miễn phí, giá và yêu cầu TLS tùy nhà cung cấp.

1. Tạo MySQL database ở nhà cung cấp bạn chọn. Ghi lại host, port, tên database, username, password và CA certificate nếu dịch vụ yêu cầu TLS.
2. Mở `database.sql` trong công cụ SQL của nhà cung cấp. Chọn database đã tạo, bỏ qua hai dòng đầu (`CREATE DATABASE` và `USE cloudshop;`), rồi chạy phần tạo bảng và dữ liệu mẫu.
3. Đẩy các file `Dockerfile` và `render.yaml` lên GitHub cùng mã nguồn.
4. Trên Render, chọn **New → Blueprint**, kết nối GitHub, chọn repository Sóng Shop rồi triển khai. Render đọc `render.yaml` và yêu cầu nhập các biến:
   - `DB_HOST`: hostname MySQL
   - `DB_PORT`: cổng MySQL do nhà cung cấp cấp
   - `DB_NAME`: tên database
   - `DB_USER`: username database
   - `DB_PASS`: password database
5. Nếu nhà cung cấp yêu cầu CA certificate, thêm file CA trong mục **Secret Files** của dịch vụ Render, ví dụ `mysql-ca.pem`, rồi đặt `DB_SSL_CA=/etc/secrets/mysql-ca.pem`. Không tắt xác minh TLS để né lỗi chứng chỉ.
6. Sau khi trạng thái dịch vụ trên Render là **Live**, mở URL `.onrender.com`, đăng ký tài khoản rồi cấp role admin trong MySQL:

   ```sql
   UPDATE users SET role = 'admin' WHERE email = 'email-cua-ban@example.com';
   ```

   Đăng xuất rồi đăng nhập lại để phiên đăng nhập nhận quyền admin.

Nếu deploy báo lỗi kết nối database, kiểm tra lại host/port/credentials, quyền truy cập mạng của database và TLS/CA. Database phải cho phép kết nối từ dịch vụ Render; ưu tiên allowlist/IP hoặc phương án mạng riêng mà nhà cung cấp hỗ trợ.

## Ghi chú triển khai

- Mật khẩu được băm, truy vấn dùng prepared statements, form POST có CSRF token. Checkout tính lại giá từ CSDL và cập nhật tồn kho trong transaction.
- Giỏ hàng hiện dùng PHP session trên máy chạy ứng dụng; session có thể mất khi dịch vụ khởi động lại và không chia sẻ giữa nhiều instance. Muốn mở rộng nhiều instance, cần chuyển session/giỏ hàng sang Redis hoặc lưu bền vững trong database.
- Ảnh sản phẩm hiện lưu URL; dùng URL Cloudinary trong trường ảnh khi quản trị. Chưa tích hợp tải ảnh trực tiếp lên Cloudinary.
- Thanh toán hiện hỗ trợ COD và ghi nhận chuyển khoản, chưa tích hợp cổng thanh toán trực tuyến. Không thu thập/lưu số thẻ ngân hàng.
- Trước khi dùng thật, bật HTTPS, cấu hình sao lưu database, kiểm tra quyền truy cập mạng và thiết lập giám sát.
