import React, { useMemo } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';

export default function Edit({ user, companies = [] }) {
    const { flash, auth } = usePage().props;
    const isTargetAdmin = user.role === 'administrator';
    // Manager (Tier 3) ปรับได้เฉพาะบทบาท (Promote/Demote) ข้อมูลอื่นสงวนให้ Administrator
    const isAdmin = auth.user?.role === 'administrator';
    const lockedClass = 'bg-gray-100 cursor-not-allowed';

    const { data, setData, put, processing, errors } = useForm({
        name: user.name || '',
        email: user.email || '',
        password: '',
        password_confirmation: '',
        role: user.role || 'helpdesk',
        company: user.company || '',
        department: user.department || '',
        phone: user.phone || '',
        is_active: Boolean(user.is_active),
    });

    const departments = useMemo(() => {
        if (!data.company) return [];
        const comp = companies.find((c) => c.name === data.company);
        return comp && comp.departments ? comp.departments : [];
    }, [data.company, companies]);

    const handleCompanyChange = (e) => {
        const val = e.target.value;
        setData((prev) => ({
            ...prev,
            company: val,
            department: '',
        }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        put(route('users.update', user.id));
    };

    const handleForceResetPassword = () => {
        if (confirm('ระบบจะส่งลิงก์ตั้งรหัสผ่านใหม่ไปที่อีเมลนี้ ยืนยันหรือไม่?')) {
            router.post(route('users.force_reset_password', user.id));
        }
    };

    return (
        <>
            <Head title="แก้ไขผู้ใช้งานทีม IT" />

            <header className="bg-white shadow">
                <div className="max-w-7xl mx-auto py-4 sm:py-6 px-4 sm:px-6 lg:px-8">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                        <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                            {isAdmin ? 'แก้ไขผู้ใช้งานทีม IT' : 'ปรับบทบาทผู้ใช้งานทีม IT'}
                        </h2>
                        <button
                            type="button"
                            onClick={handleForceResetPassword}
                            className="inline-flex items-center px-4 py-2 bg-yellow-500 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-yellow-600 focus:outline-none focus:ring-2 focus:ring-yellow-500 focus:ring-offset-2 transition duration-150 shadow-sm"
                        >
                            ส่งลิงก์รีเซ็ตรหัสผ่าน
                        </button>
                    </div>
                </div>
            </header>

            <div className="py-4 sm:py-6">
                <div className="max-w-2xl mx-auto sm:px-6 lg:px-8">
                    {flash?.success && (
                        <div className="mb-4 bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative">
                            <span>{flash.success}</span>
                        </div>
                    )}
                    {flash?.error && (
                        <div className="mb-4 bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative">
                            <span>{flash.error}</span>
                        </div>
                    )}

                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 text-gray-900">
                            <form onSubmit={handleSubmit} className="space-y-4">
                                {!isAdmin && (
                                    <div className="bg-amber-50 border border-amber-200 text-amber-800 text-sm px-4 py-3 rounded-md">
                                        หัวหน้างาน (Manager) ปรับได้เฉพาะบทบาท (เลื่อนขั้น/ลดบทบาท) เท่านั้น การแก้ไขข้อมูลอื่นสงวนไว้สำหรับผู้ดูแลระบบ
                                    </div>
                                )}
                                {/* Name */}
                                <div>
                                    <label htmlFor="name" className="block font-medium text-sm text-gray-700">
                                        ชื่อ-นามสกุล <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="name"
                                        type="text"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        readOnly={isTargetAdmin || !isAdmin}
                                        className={`border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm block mt-1 w-full ${
                                            isTargetAdmin || !isAdmin ? lockedClass : ''
                                        }`}
                                        required
                                        autoFocus={isAdmin && !isTargetAdmin}
                                    />
                                    {isTargetAdmin && (
                                        <p className="text-xs text-gray-500 mt-1">ไม่อนุญาตให้แก้ไขชื่อของบัญชีผู้ดูแลระบบสูงสุด</p>
                                    )}
                                    {errors.name && <p className="mt-1 text-sm text-red-600">{errors.name}</p>}
                                </div>

                                {/* Email */}
                                <div>
                                    <label htmlFor="email" className="block font-medium text-sm text-gray-700">
                                        อีเมล <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="email"
                                        type="email"
                                        value={data.email}
                                        onChange={(e) => setData('email', e.target.value)}
                                        readOnly={!isAdmin}
                                        className={`border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm block mt-1 w-full ${
                                            !isAdmin ? lockedClass : ''
                                        }`}
                                        required
                                    />
                                    {errors.email && <p className="mt-1 text-sm text-red-600">{errors.email}</p>}
                                </div>

                                {isAdmin && (
                                <>
                                {/* Password */}
                                <div>
                                    <label htmlFor="password" className="block font-medium text-sm text-gray-700">
                                        รหัสผ่านใหม่ (เว้นว่างไว้หากไม่ต้องการเปลี่ยน)
                                    </label>
                                    <input
                                        id="password"
                                        type="password"
                                        value={data.password}
                                        onChange={(e) => setData('password', e.target.value)}
                                        autoComplete="new-password"
                                        className="border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm block mt-1 w-full"
                                    />
                                    {errors.password && <p className="mt-1 text-sm text-red-600">{errors.password}</p>}
                                </div>

                                {/* Confirm Password */}
                                <div>
                                    <label htmlFor="password_confirmation" className="block font-medium text-sm text-gray-700">
                                        ยืนยันรหัสผ่านใหม่ (เว้นว่างไว้หากไม่ต้องการเปลี่ยน)
                                    </label>
                                    <input
                                        id="password_confirmation"
                                        type="password"
                                        value={data.password_confirmation}
                                        onChange={(e) => setData('password_confirmation', e.target.value)}
                                        autoComplete="new-password"
                                        className="border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm block mt-1 w-full"
                                    />
                                    {errors.password_confirmation && (
                                        <p className="mt-1 text-sm text-red-600">{errors.password_confirmation}</p>
                                    )}
                                </div>
                                </>
                                )}

                                {/* Role */}
                                <div>
                                    <label htmlFor="role" className="block font-medium text-sm text-gray-700">
                                        ตำแหน่ง (Role) <span className="text-red-500">*</span>
                                    </label>
                                    <select
                                        id="role"
                                        value={data.role}
                                        onChange={(e) => setData('role', e.target.value)}
                                        className="block mt-1 w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                        required
                                    >
                                        <option value="user">End User / ผู้ใช้งานทั่วไป</option>
                                        <option value="helpdesk">Service Desk Agent (Tier 1)</option>
                                        <option value="technician">Technical Specialist (Tier 2)</option>
                                        {isAdmin && <option value="manager">IT Service Manager (Tier 3)</option>}
                                        {(auth.user?.role === 'administrator' || user.role === 'administrator') && (
                                            <option value="administrator">System Administrator</option>
                                        )}
                                    </select>
                                    {errors.role && <p className="mt-1 text-sm text-red-600">{errors.role}</p>}
                                </div>

                                {/* Company */}
                                <div>
                                    <label htmlFor="company" className="block font-medium text-sm text-gray-700">
                                        บริษัท <span className="text-red-500">*</span>
                                    </label>
                                    <select
                                        id="company"
                                        value={data.company}
                                        onChange={handleCompanyChange}
                                        disabled={!isAdmin}
                                        className="block mt-1 w-full pl-3 pr-9 border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm disabled:bg-gray-100 disabled:cursor-not-allowed"
                                        required
                                    >
                                        <option value="">เลือกบริษัท</option>
                                        {companies.map((comp) => (
                                            <option key={comp.id} value={comp.name}>
                                                {comp.name}
                                            </option>
                                        ))}
                                    </select>
                                    {errors.company && <p className="mt-1 text-sm text-red-600">{errors.company}</p>}
                                </div>

                                {/* Department */}
                                <div>
                                    <label htmlFor="department" className="block font-medium text-sm text-gray-700">
                                        หน่วยงาน/แผนก (Department)
                                    </label>
                                    <select
                                        id="department"
                                        value={data.department}
                                        onChange={(e) => setData('department', e.target.value)}
                                        disabled={!isAdmin || !data.company || departments.length === 0}
                                        className="block mt-1 w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm disabled:bg-gray-100 disabled:cursor-not-allowed"
                                    >
                                        <option value="">เลือกแผนก</option>
                                        {departments.map((dept) => (
                                            <option key={dept.id} value={dept.name}>
                                                {dept.name}
                                            </option>
                                        ))}
                                    </select>
                                    {data.company && departments.length === 0 && (
                                        <p className="mt-1 text-sm text-gray-500">บริษัทนี้ยังไม่มีการตั้งค่าแผนก</p>
                                    )}
                                    {errors.department && <p className="mt-1 text-sm text-red-600">{errors.department}</p>}
                                </div>

                                {/* Phone */}
                                <div>
                                    <label htmlFor="phone" className="block font-medium text-sm text-gray-700">
                                        เบอร์โทรศัพท์ (ไม่บังคับ)
                                    </label>
                                    <input
                                        id="phone"
                                        type="text"
                                        value={data.phone}
                                        onChange={(e) => setData('phone', e.target.value)}
                                        readOnly={!isAdmin}
                                        className={`border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm block mt-1 w-full ${
                                            !isAdmin ? lockedClass : ''
                                        }`}
                                    />
                                    {errors.phone && <p className="mt-1 text-sm text-red-600">{errors.phone}</p>}
                                </div>

                                {/* Status (is_active) */}
                                <div className="mt-6 flex items-center">
                                    <input
                                        id="is_active"
                                        type="checkbox"
                                        checked={data.is_active}
                                        onChange={(e) => setData('is_active', e.target.checked)}
                                        disabled={!isAdmin}
                                        className="h-4 w-4 text-indigo-600 border-gray-300 rounded focus:ring-indigo-500"
                                    />
                                    <label htmlFor="is_active" className="ml-2 block text-sm text-gray-900 font-medium">
                                        บัญชีนี้เปิดใช้งานอยู่ (Active)
                                    </label>
                                </div>

                                <div className="flex items-center justify-end pt-4 gap-3">
                                    <Link
                                        href={route('users.index')}
                                        className="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition duration-150"
                                    >
                                        ยกเลิก
                                    </Link>
                                    <button
                                        type="submit"
                                        disabled={processing}
                                        className="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition duration-150 shadow-sm disabled:opacity-50"
                                    >
                                        {processing ? 'กำลังบันทึก...' : 'บันทึกการแก้ไข'}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
