/**
 * Tailwind สำหรับหน้า Blade แบบ Standalone ที่ไม่ได้ใช้ Layout หลักของระบบ
 * (หน้าพิมพ์ P-CAR Form 4 และหน้าผูกบัญชี LINE LIFF)
 *
 * ใช้ค่าเริ่มต้นของ Tailwind ทั้งหมด (ไม่มีฟอนต์ Prompt และไม่มีปลั๊กอิน forms)
 * เพื่อให้หน้าตาเหมือนเดิมทุกพิกเซลเมื่อเลิกใช้ cdn.tailwindcss.com
 * และทำงานได้แม้เครือข่ายภายในไม่มีอินเทอร์เน็ต
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    content: [
        './resources/views/tickets/print.blade.php',
        './resources/views/line/liff-login.blade.php',
    ],
    theme: {
        extend: {},
    },
    plugins: [],
};
