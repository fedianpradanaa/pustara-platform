<template>
    <section class="rounded-lg bg-white p-6 shadow-md">
        <h1 class="text-xl font-semibold text-slate-800">Mapping Buku ke Client</h1>
        <p class="mt-2 text-sm text-slate-600">Mapping membuat PO dalam antrean supplier. Harga hibah nol; setelah siap, kirim atau setujui melalui tombol di Data PO.</p>

        <label class="mt-5 block text-sm font-medium text-slate-700">Edit PO yang sudah dimapping
            <select v-model="selectedOrderKey" class="mt-1 w-full rounded border-gray-300" @change="selectOrder">
                <option value="">Buat mapping baru</option>
                <option v-for="order in orders" :key="orderKey(order)" :value="orderKey(order)">
                    {{ order.po_number }} — {{ order.client_name }} — {{ String(order.status) === '3' ? 'Tampil ke supplier' : 'Menunggu supplier' }}
                </option>
            </select>
        </label>
        <p v-if="editingOrder" class="mt-2 rounded bg-amber-50 p-3 text-sm text-amber-800">
            Perubahan penjualan memerlukan approval ulang; mapping lama tetap aktif sampai disetujui. PO yang sudah tampil ke supplier akan ditarik sementara.
        </p>

        <form class="mt-6 space-y-5" @submit.prevent="submit">
            <div class="grid gap-4 md:grid-cols-3">
                <label class="text-sm font-medium text-slate-700">Client
                    <select v-model="form.client_id" required class="mt-1 w-full rounded border-gray-300" :disabled="!!editingOrder">
                        <option value="">Pilih client</option>
                        <option v-for="client in clients" :key="client.client_id" :value="client.client_id">{{ client.instansi_name }}</option>
                    </select>
                </label>
                <label class="text-sm font-medium text-slate-700">Tipe default untuk buku baru
                    <select v-model="form.po_type" class="mt-1 w-full rounded border-gray-300">
                        <option value="1">Pembelian</option>
                        <option value="2">Hibah</option>
                    </select>
                </label>
                <label v-if="!editingOrder" class="text-sm font-medium text-slate-700">Nomor PO (kosongkan untuk otomatis)
                    <input v-model.trim="form.po_number" maxlength="50" class="mt-1 w-full rounded border-gray-300" />
                </label>
                <label v-if="hasSales" class="text-sm font-medium text-slate-700">Persentase supplier untuk penjualan (%)
                    <input v-model.number="form.persentase_supplier" type="number" min="0.01" max="100" step="any" required class="mt-1 w-full rounded border-gray-300" />
                </label>
            </div>
            <div>
                <label for="book-search" class="text-sm font-medium text-slate-700">Cari buku atau supplier</label>
                <input id="book-search" v-model="search" type="search" class="mt-1 w-full rounded border-gray-300" placeholder="Judul, ID buku, atau supplier" />
                <p class="mt-1 text-xs text-slate-500">Buku yang sudah ada di PO tetap dapat dipertahankan; penambahan baru hanya untuk buku yang tersedia.</p>
            </div>
            <div class="max-h-96 overflow-auto rounded border border-slate-200">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 bg-slate-100"><tr><th class="p-3">Pilih</th><th class="p-3">Buku</th><th class="p-3">Supplier</th><th class="p-3">Tipe</th><th class="p-3">Harga</th><th class="p-3">Copy</th></tr></thead>
                    <tbody>
                        <tr v-for="book in filteredBooks" :key="book.book_id" class="border-t border-slate-100">
                            <td class="p-3"><input v-model="selected" type="checkbox" :value="book.book_id" :aria-label="'Pilih ' + book.title" /></td>
                            <td class="p-3">{{ book.title }} <span class="text-slate-500">({{ book.book_id }})</span><span v-if="!book.is_available || book.is_editing" class="ml-2 text-xs text-amber-700">Sudah ada di PO</span></td>
                            <td class="p-3">{{ book.supplier_name }}</td>
                            <td class="p-3"><select v-if="selected.includes(book.book_id)" v-model="types[book.book_id]" class="rounded border-gray-300" :aria-label="'Tipe ' + book.title"><option value="1">Penjualan</option><option value="2">Hibah</option></select></td>
                            <td class="p-3">{{ (types[book.book_id] || form.po_type) === '2' ? '0' : Number(book.detail_type === '1' ? book.order_sellprice : book.sellprice).toLocaleString('id-ID') }}</td>
                            <td class="p-3"><input v-if="selected.includes(book.book_id)" v-model.number="quantities[book.book_id]" type="number" min="1" step="1" required :aria-label="'Jumlah copy ' + book.title" class="w-24 rounded border-gray-300" /></td>
                        </tr>
                        <tr v-if="!filteredBooks.length"><td colspan="6" class="p-4 text-center text-slate-500">Tidak ada buku tersedia.</td></tr>
                    </tbody>
                </table>
            </div>
            <p v-if="editingOrder" class="text-sm text-slate-600">{{ selected.length }} buku dipilih untuk PO {{ editingOrder.po_number }} ({{ editingOrder.po_date }}).</p>
            <p v-else class="text-sm text-slate-600">{{ selected.length }} buku dipilih. Tanggal PO dibuat otomatis.</p>
            <button type="submit" :disabled="saving || !selected.length || loading" class="rounded bg-indigo-600 px-5 py-2 text-white disabled:opacity-50">{{ saving ? 'Menyimpan...' : editingOrder ? 'Simpan Perubahan PO' : 'Simpan Mapping' }}</button>
        </form>
    </section>
</template>

<script>
export default {
    data() {
        return {
            clients: [], books: [], orders: [], currentOrderBooks: [], selected: [], quantities: {}, types: {}, search: '', loading: true, saving: false,
            selectedOrderKey: '',
            editingOrder: null,
            form: { client_id: '', po_type: '1', po_number: '', persentase_supplier: '' },
        }
    },
    computed: {
        hasSales() {
            return this.selected.some((id) => (this.types[id] || this.form.po_type) === '1')
        },
        mappingBooks() {
            const available = new Map(this.books.map((book) => [book.book_id, book]))
            this.currentOrderBooks.forEach((book) => {
                available.set(book.book_id, { ...available.get(book.book_id), ...book })
            })
            return [...available.values()]
        },
        filteredBooks() {
            const query = this.search.trim().toLocaleLowerCase()
            return this.mappingBooks.filter((book) => [book.title, book.book_id, book.supplier_name].some((value) => String(value || '').toLocaleLowerCase().includes(query)))
        },
    },
    watch: {
        selected(ids) {
            ids.forEach((id) => {
                if (!this.types[id]) this.types[id] = this.form.po_type
                if (!this.quantities[id]) this.quantities[id] = 1
            })
        },
    },
    async created() {
        try {
            const response = await window.axios.get('/transactions/book-mapping')
            this.clients = response.data.clients
            this.books = response.data.books
            this.orders = response.data.orders
            this.books.forEach((book) => { this.quantities[book.book_id] = 1 })
            const { client_id, po_number, po_date } = this.$route.query
            const order = this.orders.find((item) => item.client_id === client_id && item.po_number === po_number && item.po_date === po_date)
            if (order) {
                this.selectedOrderKey = this.orderKey(order)
                await this.loadOrder(order)
            }
        } catch (error) {
            this.$notyf.error(error.response?.data?.message || 'Gagal memuat data mapping.')
        } finally {
            this.loading = false
        }
    },
    methods: {
        orderKey(order) {
            return `${order.client_id}|${order.po_number}|${order.po_date}`
        },
        async selectOrder() {
            if (!this.selectedOrderKey) {
                this.editingOrder = null
                this.currentOrderBooks = []
                this.selected = []
                this.quantities = Object.fromEntries(this.books.map((book) => [book.book_id, 1]))
                this.types = {}
                this.form = { client_id: '', po_type: '1', po_number: '', persentase_supplier: '' }
                return
            }
            const order = this.orders.find((item) => this.orderKey(item) === this.selectedOrderKey)
            if (order) await this.loadOrder(order)
        },
        async loadOrder(order) {
            this.loading = true
            this.editingOrder = null
            this.currentOrderBooks = []
            this.selected = []
            try {
                const response = await window.axios.get('/transactions/book-mapping/order', {
                    params: { client_id: order.client_id, po_number: order.po_number, po_date: order.po_date },
                })
                this.editingOrder = response.data.order
                this.currentOrderBooks = response.data.books
                this.selected = response.data.books.map((book) => book.book_id)
                this.quantities = Object.fromEntries(response.data.books.map((book) => [book.book_id, book.qty]))
                this.types = Object.fromEntries(response.data.books.map((book) => [book.book_id, String(book.detail_type)]))
                this.form.client_id = order.client_id
                this.form.po_type = String(order.po_type)
                this.form.persentase_supplier = order.persentase_supplier || ''
            } catch (error) {
                this.$notyf.error(error.response?.data?.message || 'Gagal memuat detail PO.')
                this.selectedOrderKey = ''
                this.types = {}
                this.form = { client_id: '', po_type: '1', po_number: '', persentase_supplier: '' }
            } finally {
                this.loading = false
            }
        },
        async submit() {
            if (this.saving || !this.selected.length) return
            this.saving = true
            try {
                const payload = {
                    ...this.form,
                    persentase_supplier: this.hasSales ? this.form.persentase_supplier : null,
                    books: this.selected.map((book_id) => ({ book_id, qty: this.quantities[book_id], po_type: this.types[book_id] || this.form.po_type })),
                }
                let response
                if (this.editingOrder) {
                    response = await window.axios.put('/transactions/book-mapping/order', {
                        ...payload,
                        client_id: this.editingOrder.client_id,
                        po_number: this.editingOrder.po_number,
                        po_date: this.editingOrder.po_date,
                    })
                } else {
                    response = await window.axios.post('/transactions/book-mapping', payload)
                }
                const message = this.editingOrder
                    ? response.data.message
                    : `${response.data.message} Nomor PO: ${response.data.po_number}`
                this.$notyf.success(message)
                this.$router.push({ name: 'data_po' })
            } catch (error) {
                const errors = error.response?.data?.errors
                if (errors) Object.values(errors).forEach((messages) => this.$notyf.error(messages.join(', ')))
                else this.$notyf.error(error.response?.data?.message || (this.editingOrder ? 'Gagal memperbarui PO.' : 'Gagal membuat mapping.'))
            } finally {
                this.saving = false
            }
        },
    },
}
</script>
