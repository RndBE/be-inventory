@section('title', 'Edit Pengajuan | BE INVENTORY')
<x-app-layout>
    @props(['variant' => ''])
    <x-app.secondary-header :variant="$attributes['headerVariant']">
        <div class="flex">
            <div class="grid grid-flow-col sm:auto-cols-max justify-start sm:justify-end gap-2">
                <div class="w-full md:block md:w-auto">
                    <ol class="inline-flex items-center space-x-1 md:space-x-2 rtl:space-x-reverse">
                        <li class="flex items-center">
                            <span class="text-xs">Edit Bahan Keluar</span>
                        </li>
                    </ol>
                </div>
            </div>
        </div>

        <!-- Header: Right side -->
        <div class="flex items-center space-x-3">
            <div class="p-1 flex items-center justify-end gap-x-2">
                <a href="{{ route('bahan-keluars.index') }}" type="button" class="rounded-md bg-red-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-500">Kembali</a>

                @if($bahan_keluar->status === 'Belum disetujui')
                    {{-- Tombol Tolak --}}
                    <button type="button" onclick="document.getElementById('modalTolak').classList.remove('hidden')"
                        class="rounded-md bg-gray-800 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-800">
                        Tolak
                    </button>
                    {{-- Tombol Simpan --}}
                    <button id="saveButton" type="submit" class="rounded-md bg-indigo-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">Simpan</button>
                @endif
            </div>
        </div>
    </x-app.secondary-header>
    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-9xl mx-auto">
        @if (session('success'))
            <div id="successAlert" class="flex items-center p-4 mb-4 text-sm text-green-800 border border-green-300 rounded-lg bg-green-50 dark:bg-gray-800 dark:text-green-400 dark:border-green-800" role="alert">
                <svg class="flex-shrink-0 inline w-4 h-4 me-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                    <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                </svg>
                <span class="sr-only">Info</span>
                <div>
                    <strong class="font-bold">Success!</strong>
                    <span class="font-medium">{{ session('success') }}</span>
                </div>
            </div>

        @endif

        @if ($errors->any())
            <div id="errorAlert" class="flex items-center p-4 mb-4 text-sm text-red-800 border border-red-300 rounded-lg bg-red-50 dark:bg-gray-800 dark:text-red-400 dark:border-red-800" role="alert">
                <svg class="flex-shrink-0 inline w-4 h-4 me-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                    <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                </svg>
                <span class="sr-only">Info</span>
                <div>
                    <strong class="font-bold">Error!</strong>
                    <span class="font-medium">{{ $errors->first('error') }}</span>
                    @foreach ($errors->all() as $error)
                        <span class="font-medium">{{ $error }}</span><br>
                    @endforeach
                </div>
            </div>
        @endif


        <div class="sm:flex sm:justify-between sm:items-center mb-2">
        </div>

        <div class="w-full bg-white border border-gray-200 rounded-lg p-4 shadow sm:p-8 dark:bg-gray-800 dark:border-gray-700">
            <form action="{{ route('bahan-keluars.update', $bahan_keluar->id) }}" method="POST" enctype="multipart/form-data" id="produksiForm">
                @csrf
                @method('PUT')
                <div class="space-y-6">
                    <div>
                        <div class="border-b border-gray-900/10 pb-2 mb-2">
                            <div class="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
                                <div class="flex items-center">
                                    <label for="kode_transaksi" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4">Kode Transaksi</label>
                                    <input type="text" id="kode_transaksi" value="{{ $bahan_keluar->kode_transaksi }}" disabled placeholder="PR - " class="block rounded-md w-3/4 border-gray-300 bg-gray-100 py-1.5 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6" readonly>
                                </div>

                                <div class="flex items-center">
                                    <label for="tujuan" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4">
                                        Project <sup class="text-red-500 text-base">*</sup>
                                    </label>
                                    <input
                                        type="text"
                                        id="tujuan"
                                        name="tujuan" disabled
                                        value="{{ old('tujuan', $bahan_keluar->tujuan) }}"
                                        class="w-3/4 block rounded-md border-0 py-1.5 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                                </div>


                                <div class="flex items-center">
                                    <label for="divisi" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4">
                                        Divisi <sup class="text-red-500 text-base">*</sup>
                                    </label>
                                    <select disabled name="divisi" id="divisi" class="dark:text-gray-400 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 block rounded-md border-0 py-1.5 w-3/4 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6" autofocus required>
                                        <option value="">-- Pilih Divisi --</option>
                                        <option value="Produksi" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Produksi' ? 'selected' : '' }}>Produksi</option>
                                        <option value="Teknisi" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Teknisi' ? 'selected' : '' }}>Teknisi</option>
                                        <option value="RnD" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'RnD' ? 'selected' : '' }}>RnD</option>
                                        <option value="Publikasi" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Publikasi' ? 'selected' : '' }}>Publikasi</option>
                                        <option value="Software" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Software' ? 'selected' : '' }}>Software</option>
                                        <option value="Marketing" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Marketing' ? 'selected' : '' }}>Marketing</option>
                                        <option value="Purchasing" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Purchasing' ? 'selected' : '' }}>Purchasing</option>
                                        <option value="HSE" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'HSE' ? 'selected' : '' }}>HSE</option>
                                        <option value="OP" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'OP' ? 'selected' : '' }}>OP</option>
                                        <option value="Administrasi" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Administrasi' ? 'selected' : '' }}>Administrasi</option>
                                        <option value="Sekretaris" {{ (old('divisi') ?? $bahan_keluar->divisi) == 'Sekretaris' ? 'selected' : '' }}>Sekretaris</option>
                                    </select>
                                </div>

                                {{-- <div class="flex items-center">
                                    <label for="mulai_bahan_keluar" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4">Mulai bahan_keluar<sup class="text-red-500 text-base">*</sup></label>
                                    <div class="relative w-3/4">
                                        <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                            <svg class="w-3 h-3 text-gray-500 dark:text-gray-400" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                                                <path d="M20 4a2 2 0 0 0-2-2h-2V1a1 1 0 0 0-2 0v1h-3V1a1 1 0 0 0-2 0v1H6V1a1 1 0 0 0-2 0v1H2a2 2 0 0 0-2 2v2h20V4ZM0 18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8H0v10Zm5-8h10a1 1 0 0 1 0 2H5a1 1 0 0 1 0-2Z"/>
                                            </svg>
                                        </div>
                                        <input type="text" value="{{ $bahan_keluar->mulai_bahan_keluar }}" name="mulai_bahan_keluar" id="datetimepicker" placeholder="Pilih tanggal dan waktu" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-md focus:ring-blue-500 focus:border-blue-500 block w-full py-1.5 pl-10 sm:text-sm sm:leading-6 cursor-default pointer-events-none" {{ $bahan_keluar->status === 'Selesai' ? 'disabled' : '' }} readonly required>
                                    </div>
                                    @error('mulai_bahan_keluar')
                                    <p class="text-red-500 text-sm mt-1">{{ $message }}</p>
                                @enderror
                                </div> --}}

                                <div class="flex items-center">
                                    <label for="keterangan" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4">
                                        Keterangan <sup class="text-red-500 text-base">*</sup>
                                    </label>
                                    <textarea disabled id="keterangan" name="keterangan" class="w-3/4 block rounded-md border-0 py-1.5 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">{{ old('keterangan', $bahan_keluar->keterangan) }}</textarea>
                                </div>

                                @if($bahan_keluar->status === 'Belum disetujui')
                                    <div class="sm:col-span-2">
                                        @include('components.approval-kendala-field', [
                                            'value' => $bahan_keluar->kendalaApproval('Purchasing'),
                                            'fieldId' => 'kendala_purchasing'
                                        ])
                                    </div>
                                @elseif($bahan_keluar->kendalaApproval('Purchasing'))
                                    <div class="sm:col-span-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                                        <span class="font-semibold">Kendala Purchasing:</span>
                                        {{ $bahan_keluar->kendalaApproval('Purchasing') }}
                                    </div>
                                @endif

                                <div class="flex items-center">
                                    <label for="datepicker-autohide" class="block text-sm font-medium leading-6 text-gray-900 mr-2 w-1/4"></label>
                                    <div class="relative w-3/4 mr-2">
                                        <div class="flex items-center me-4">
                                            <p class="text-red-500 text-sm"><sup>*</sup>) Wajib diisi</p>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>
                        <livewire:edit-bahan-keluar-cart :bahanKeluarId="$bahanKeluarId" />
                    </div>
                </div>
            </form>
        </div>
    </div>
    {{-- @include('pages.pengajuan.selesai') --}}

    {{-- Modal Konfirmasi Tolak --}}
    @if($bahan_keluar->status === 'Belum disetujui')
    <div id="modalTolak" class="hidden fixed inset-0 z-50 flex items-center justify-center"
        style="background-color: rgba(0,0,0,0.5); backdrop-filter: blur(4px);">
        <div class="bg-white rounded-xl shadow-xl p-6 w-full max-w-md mx-4">
            <div class="flex items-center gap-3 mb-4">
                <div class="flex-shrink-0 w-10 h-10 rounded-full bg-red-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-800">Konfirmasi Penolakan</h3>
                    <p class="text-sm text-gray-500">Kode: {{ $bahan_keluar->kode_transaksi }}</p>
                </div>
            </div>

            <p class="text-sm text-gray-600 mb-6">
                Apakah Anda yakin ingin <span class="font-semibold text-red-600">menolak</span> pengajuan bahan keluar ini?
                Status akan berubah menjadi <span class="font-bold text-red-600">DITOLAK</span> dan notifikasi akan dikirim ke pengaju via WhatsApp.
            </p>

            <div class="flex justify-end gap-3">
                <button type="button"
                    onclick="document.getElementById('modalTolak').classList.add('hidden')"
                    class="rounded-md px-4 py-2 text-sm font-semibold text-gray-700 bg-gray-100 hover:bg-gray-200">
                    Batal
                </button>

                {{-- Form tersembunyi untuk submit PUT tolakPurchasing --}}
                <form method="POST" action="{{ route('bahan-keluars.tolakPurchasing', $bahan_keluar->id) }}">
                    @csrf
                    @method('PUT')
                    @include('components.approval-kendala-field', [
                        'value' => $bahan_keluar->kendalaApproval('Purchasing'),
                        'fieldId' => 'kendala_tolak_purchasing'
                    ])
                    <button type="submit"
                        class="rounded-md px-4 py-2 text-sm font-semibold text-white bg-red-600 hover:bg-red-700">
                        Ya, Tolak Pengajuan
                    </button>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Dialog konfirmasi harga Rp 0: muncul saat Simpan ditekan dan ada item
         Rp 0 di keranjang, supaya harga yang lupa diisi tidak lolos begitu saja. --}}
    @if($bahan_keluar->status === 'Belum disetujui')
    <div id="modalHargaNol" class="hidden fixed inset-0 z-50 flex items-center justify-center"
        style="background-color: rgba(0,0,0,0.5); backdrop-filter: blur(4px);">
        <div class="bg-white rounded-xl shadow-xl p-6 w-full max-w-md mx-4">
            <div class="flex items-center gap-3 mb-4">
                <div class="flex-shrink-0 w-10 h-10 rounded-full bg-yellow-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-800">Yakin harga Rp 0?</h3>
                    <p class="text-sm text-gray-500">Kode: {{ $bahan_keluar->kode_transaksi }}</p>
                </div>
            </div>

            <p class="text-sm text-gray-600 mb-3">
                Item berikut dikeluarkan dengan harga <span class="font-semibold text-yellow-800">Rp 0</span>.
                Setelah disetujui, stok terpotong dengan harga itu dan HPP produksinya ikut Rp 0.
            </p>
            <ul id="modalHargaNolDaftar" class="text-sm text-gray-800 font-semibold list-disc list-inside mb-3"></ul>
            <p class="text-sm text-gray-600 mb-3">
                Setujui hanya kalau harga Rp 0 memang benar (misalnya ganti rugi vendor), bukan harga yang lupa diisi di Bahan Masuk.
            </p>
            {{-- Alasan diisi di sini, lalu disalin ke kolom Kendala / Catatan Proses
                 di halaman saat disetujui, jadi tersimpan lewat jalur yang sama. --}}
            <label for="modalHargaNolAlasan" class="block mb-1 text-sm font-medium text-gray-900">
                Alasan harga Rp 0 <span class="text-red-600">*</span>
            </label>
            <textarea id="modalHargaNolAlasan" rows="3" maxlength="2000"
                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5"
                placeholder="Contoh: ganti rugi vendor cutting atas kesalahan potong, jasa tidak ditagih."></textarea>
            <p class="mt-1 mb-6 text-xs text-gray-500">Wajib diisi. Tombol Ya, Setujui aktif setelah alasan ditulis, dan alasannya tersimpan di Kendala / Catatan Proses.</p>

            <div class="flex justify-end gap-3">
                <button type="button" id="modalHargaNolBatal"
                    class="rounded-md px-4 py-2 text-sm font-semibold text-gray-700 bg-gray-100 hover:bg-gray-200">
                    Batal, periksa dulu
                </button>
                <button type="button" id="modalHargaNolLanjut" disabled
                    class="rounded-md px-4 py-2 text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed">
                    Ya, Setujui
                </button>
            </div>
        </div>
    </div>
    @endif

    <script>
        const saveBtn = document.getElementById('saveButton');
        if (saveBtn) {
            const formApprove = document.getElementById('produksiForm');
            const modalHargaNol = document.getElementById('modalHargaNol');
            const kolomKendala = document.getElementById('kendala_purchasing');
            const alasanHargaNol = document.getElementById('modalHargaNolAlasan');
            const tombolLanjutHargaNol = document.getElementById('modalHargaNolLanjut');

            // Ya, Setujui hanya aktif setelah alasan ditulis.
            function sinkronTombolLanjut() {
                tombolLanjutHargaNol.disabled = alasanHargaNol.value.trim() === '';
            }

            saveBtn.addEventListener('click', function() {
                // Peringatan Rp 0 dirender komponen Livewire, jadi dibaca dari DOM
                // saat tombol ditekan, bukan saat halaman dimuat.
                const peringatan = document.querySelector('[data-harga-nol]');
                if (!peringatan || !modalHargaNol) {
                    formApprove.submit();
                    return;
                }

                const daftar = document.getElementById('modalHargaNolDaftar');
                daftar.innerHTML = '';
                peringatan.querySelectorAll('li').forEach(function(li) {
                    const item = document.createElement('li');
                    item.textContent = li.textContent.trim();
                    daftar.appendChild(item);
                });

                // Kalau Purchasing sudah menulis sesuatu di kolom Kendala halaman,
                // dibawa ke dialog supaya tidak perlu mengetik ulang.
                alasanHargaNol.value = kolomKendala ? kolomKendala.value : '';
                sinkronTombolLanjut();
                modalHargaNol.classList.remove('hidden');
                alasanHargaNol.focus();
            });

            if (modalHargaNol) {
                alasanHargaNol.addEventListener('input', sinkronTombolLanjut);

                document.getElementById('modalHargaNolBatal').addEventListener('click', function() {
                    // Tulisan yang sudah diketik tidak hilang kalau dialog ditutup.
                    if (kolomKendala) {
                        kolomKendala.value = alasanHargaNol.value;
                    }
                    modalHargaNol.classList.add('hidden');
                });

                tombolLanjutHargaNol.addEventListener('click', function() {
                    const alasan = alasanHargaNol.value.trim();
                    if (!alasan || !kolomKendala) {
                        return;
                    }
                    // Alasan disimpan lewat kolom Kendala / Catatan Proses yang sama.
                    kolomKendala.value = alasan;
                    this.disabled = true;
                    formApprove.submit();
                });
            }
        }
    </script>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            flatpickr("#datetimepicker", {
                enableTime: true,
                dateFormat: "Y-m-d H:i:S",
                time_24hr: true // Menggunakan format 24 jam
            });
        });
    </script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const delay = 5000;

            const successAlert = document.getElementById('successAlert');
            if (successAlert) {
                setTimeout(() => { successAlert.style.display = 'none'; }, delay);
            }

            const errorAlert = document.getElementById('errorAlert');
            if (errorAlert) {
                setTimeout(() => { errorAlert.style.display = 'none'; }, delay);
            }
        });
    </script>
    <script>
        setTimeout(function() {
            const errorMessages = document.querySelectorAll('.error-message');
            errorMessages.forEach(function(message) {
                message.style.display = 'none';
            });
        }, 3000);
    </script>
</x-app-layout>
