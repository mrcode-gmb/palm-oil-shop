<x-shop-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Record New Sale
        </h2>
    </x-slot>

    <div class="max-w-4xl">
        <div class="bg-white overflow-hidden shadow-sm rounded-lg">
            <div class="p-6">
                <!-- Session Messages -->
                @if (session('success'))
                    <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4" role="alert">
                        <strong class="font-bold">Success!</strong>
                        <span class="block sm:inline">{{ session('success') }}</span>
                    </div>
                @endif

                @if (session('error'))
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4" role="alert">
                        <strong class="font-bold">Error!</strong>
                        <span class="block sm:inline">{{ session('error') }}</span>
                    </div>
                @endif

                @if ($errors->any())
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4" role="alert">
                        <strong class="font-bold">Please fix the following errors:</strong>
                        <ul class="mt-3 list-disc list-inside">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('sales.store') }}" class="space-y-6">
                    @csrf

                    <!-- Products Section -->
                    <div class="space-y-4" id="products-container">
                        <h3 class="text-lg font-medium leading-6 text-gray-900">Products</h3>
                        <!-- Product Row Template -->
                        <div class="product-row grid grid-cols-12 gap-4 items-center p-3 bg-gray-50 rounded-lg" data-row-id="0">
                            <!-- Product Select (Direct from Purchases for all roles) -->
                            <div class="col-span-12 md:col-span-3">
                                <label class="block text-sm font-medium text-gray-700">Product</label>
                                <select name="products[0][product_id]" class="product-select mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500" required>
                                    <option value="">Select a product</option>
                                    @foreach($products as $product)
                                        <option value="{{ $product->id }}" data-price="{{ $product->purchase_price }}" data-stock="{{ $product->quantity }}">{{ $product->product->name }} (Stock: {{ $product->quantity }})</option>
                                    @endforeach
                                </select>
                                {{-- Assignments disabled: direct purchase selection used for all roles
                                @if(!auth()->user()->isAdmin())
                                    <select name="products[0][assignment_id]" class="assignment-select ...">...</select>
                                @endif
                                --}}
                            </div>

                            {{-- Customer Type (disabled with assignments) --}}

                            <!-- Selling Price -->
                            <div class="col-span-6 md:col-span-2">
                                <label class="block text-sm font-medium text-gray-700">Price (₦)</label>
                                <input type="number" name="products[0][selling_price]" step="0.01" min="0.01" required class="selling-price-input mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                            </div>

                            <!-- Quantity -->
                            <div class="col-span-6 md:col-span-2">
                                <label class="block text-sm font-medium text-gray-700">Quantitys</label>
                                <input type="number" name="products[0][quantity]"  required class="quantity-input mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                            </div>

                            <!-- Subtotal -->
                            <div class="col-span-10 md:col-span-3">
                                <label class="block text-sm font-medium text-gray-700">Subtotal</label>
                                <p class="subtotal-text mt-2 font-semibold text-gray-800">₦0.00</p>
                            </div>

                            <!-- Remove Button -->
                            <div class="col-span-2 md:col-span-1 flex items-end">
                                <button type="button" class="remove-product-btn text-red-600 hover:text-red-800" style="display: none;">
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Add Product Button -->
                    <div class="flex justify-start">
                        <button type="button" id="add-product-btn" class="bg-green-500 hover:bg-green-600 text-white font-medium py-2 px-4 rounded-md transition-colors duration-200">Add Another Product</button>
                    </div>

                    <!-- Grand Total Display -->
                    <div class="mt-6 pt-4 border-t">
                        <div class="flex justify-end items-center">
                            <span class="text-lg font-medium text-gray-700">Grand Total:</span>
                            <span id="grand-total" class="text-2xl font-bold text-gray-900 ml-4">₦0.00</span>
                        </div>
                    </div>

                    <!-- Customer Information -->
                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-gray-800">Customer Details</h3>
                            <button type="button"
                                    class="open-new-customer-modal inline-flex items-center text-sm font-medium text-blue-600 hover:text-blue-700">
                                + Add New Customer
                            </button>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label for="customer_name" class="block text-sm font-medium text-gray-700">Customer Name (Optional)</label>
                                <input type="text" 
                                       id="customer_name" 
                                       name="customer_name" 
                                       value="{{ old('customer_name') }}" 
                                       class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                                @error('customer_name')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="customer_phone" class="block text-sm font-medium text-gray-700">Customer Phone (Optional)</label>
                                <input type="tel" 
                                       id="customer_phone" 
                                       name="customer_phone" 
                                       value="{{ old('customer_phone') }}" 
                                       class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                                @error('customer_phone')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </div>

                    <!-- Payment Type -->
                    <div>
                        <label for="payment_type" class="block text-sm font-medium text-gray-700">Payment Type</label>
                        <select id="payment_type" name="payment_type" required class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                            <option value="">Select payment method</option>
                            <option value="cash" {{ old('payment_type') == 'cash' ? 'selected' : '' }}>Cash</option>
                            <option value="bank_transfer" {{ old('payment_type') == 'bank_transfer' ? 'selected' : '' }}>Bank Transfer</option>
                            <option value="pos" {{ old('payment_type') == 'pos' ? 'selected' : '' }}>POS</option>
                            <option value="mobile_money" {{ old('payment_type') == 'mobile_money' ? 'selected' : '' }}>Mobile Money</option>
                            <option value="credit" {{ old('payment_type') == 'credit' ? 'selected' : '' }}>Credit</option>
                        </select>
                        @error('payment_type')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Creditor Selection (for Credit sales) -->
                    <div id="creditor-section" class="hidden">
                        <div class="flex items-center justify-between mb-1">
                            <label for="creditor_id" class="block text-sm font-medium text-gray-700">Select Creditor</label>
                            <button type="button"
                                    class="open-new-customer-modal inline-flex items-center text-xs font-semibold text-blue-600 hover:text-blue-700">
                                + New Customer / Creditor
                            </button>
                        </div>
                        <select id="creditor_id" name="creditor_id" class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                            <option value="">Select a creditor</option>
                            @foreach($creditors as $creditor)
                                <option value="{{ $creditor->id }}" data-name="{{ $creditor->name }}" data-phone="{{ $creditor->phone ?? '' }}" {{ old('creditor_id') == $creditor->id ? 'selected' : '' }}>{{ $creditor->name }}</option>
                            @endforeach
                        </select>
                        @error('creditor_id')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div id="amount-paid-section" class="hidden">
                        <label for="amount_paid" class="block text-sm font-medium text-gray-700">Amount Paid (₦)</label>
                        <input type="number" id="amount_paid" name="amount_paid" step="0.01" min="0" value="{{ old('amount_paid', 0) }}" class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                        @error('amount_paid')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Notes -->
                    <div>
                        <label for="notes" class="block text-sm font-medium text-gray-700">Notes (Optional)</label>
                        <textarea id="notes" 
                                  name="notes" 
                                  rows="3" 
                                  class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500">{{ old('notes') }}</textarea>
                        @error('notes')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Form Actions -->
                    <div class="flex items-center justify-between pt-6 border-t border-gray-200">
                        <a href="{{ route('sales.dashboard') }}" class="bg-gray-300 hover:bg-gray-400 text-gray-800 font-medium py-2 px-4 rounded-md transition-colors duration-200">
                            Cancel
                        </a>
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-6 rounded-md transition-colors duration-200">
                            Record Sale
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Create Customer / Creditor Modal (in-page, no navigation required) -->
    <div id="new-customer-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-gray-900 bg-opacity-50 p-4">
        <div class="w-full max-w-md rounded-lg bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between border-b pb-3">
                <h3 class="text-lg font-semibold text-gray-900">Create New Customer</h3>
                <button type="button" id="close-new-customer-modal" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <form id="new-customer-form" class="mt-4 space-y-4">
                <div id="new-customer-error" class="hidden rounded-md bg-red-50 p-3 text-sm text-red-700"></div>
                <div>
                    <label for="modal_customer_name" class="block text-sm font-medium text-gray-700">Full Name *</label>
                    <input type="text" id="modal_customer_name" required class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-blue-500">
                </div>
                <div>
                    <label for="modal_customer_phone" class="block text-sm font-medium text-gray-700">Phone (Optional)</label>
                    <input type="tel" id="modal_customer_phone" class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-blue-500">
                </div>
                <div>
                    <label for="modal_customer_email" class="block text-sm font-medium text-gray-700">Email (Optional)</label>
                    <input type="email" id="modal_customer_email" class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-blue-500">
                </div>
                <div>
                    <label for="modal_customer_address" class="block text-sm font-medium text-gray-700">Address (Optional)</label>
                    <textarea id="modal_customer_address" rows="2" class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-blue-500"></textarea>
                </div>
                <div class="flex justify-end space-x-3 pt-2">
                    <button type="button" id="cancel-new-customer-modal" class="rounded-md bg-gray-200 px-4 py-2 text-sm font-medium text-gray-800 hover:bg-gray-300">Cancel</button>
                    <button type="submit" id="save-new-customer-btn" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Save Customer</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const container = document.getElementById('products-container');
        const grandTotalEl = document.getElementById('grand-total');
        let rowCounter = 1;

        // Function to initialize a new row's event listeners
        function initializeRow(row) {
            const productSelect = row.querySelector('.product-select, .assignment-select');
            const priceInput = row.querySelector('.selling-price-input');
            const quantityInput = row.querySelector('.quantity-input');
            const subtotalEl = row.querySelector('.subtotal-text');
            const removeBtn = row.querySelector('.remove-product-btn');
            const customerTypeContainer = row.querySelector('.customer-type-container');
            const customerTypeSelect = row.querySelector('.customer-type-select');

            function updateRow() {
                const selectedOption = productSelect.options[productSelect.selectedIndex];
                if (!selectedOption || !selectedOption.value) return;

                const price = parseFloat(priceInput.value) || 0;
                const quantity = parseFloat(quantityInput.value) || 0;
                const stock = parseFloat(selectedOption.dataset.stock) || 0;

                // Validate quantity against stock
                if (quantity > stock) {
                    quantityInput.setCustomValidity(`Max quantity is ${stock}`);
                    quantityInput.reportValidity();
                } else {
                    quantityInput.setCustomValidity('');
                }

                const subtotal = price * quantity;
                subtotalEl.textContent = `₦${subtotal.toLocaleString('en-NG', { minimumFractionDigits: 2 })}`;
                updateGrandTotal();
            }

            function onProductSelect() {
                const selectedOption = productSelect.options[productSelect.selectedIndex];
                if (!selectedOption || !selectedOption.value) return;

                priceInput.value = selectedOption.dataset.price || '';
                if (productSelect.classList.contains('assignment-select')) {
                    row.querySelector('.product-id-hidden').value = selectedOption.dataset.productId;
                    
                    // Handle sale prices for customer types
                    const salePricesData = selectedOption.dataset.salePrices;
                    if (salePricesData && customerTypeSelect) {
                        try {
                            const salePrices = JSON.parse(salePricesData);
                            
                            // Clear and populate customer type dropdown
                            customerTypeSelect.innerHTML = '<option value="">Select Type</option>';
                            
                            if (salePrices && salePrices.length > 0) {
                                salePrices.forEach(sp => {
                                    const option = document.createElement('option');
                                    option.value = sp.type;
                                    option.textContent = sp.type;
                                    option.dataset.price = sp.price;
                                    customerTypeSelect.appendChild(option);
                                });
                                
                                // Show customer type container
                                if (customerTypeContainer) {
                                    customerTypeContainer.style.display = 'block';
                                }
                            } else {
                                // Hide customer type container if no sale prices
                                if (customerTypeContainer) {
                                    customerTypeContainer.style.display = 'none';
                                }
                            }
                        } catch (e) {
                            console.error('Error parsing sale prices:', e);
                        }
                    }
                }
                updateRow();
            }

            function onCustomerTypeSelect() {
                const selectedOption = customerTypeSelect.options[customerTypeSelect.selectedIndex];
                if (selectedOption && selectedOption.value && selectedOption.dataset.price) {
                    priceInput.value = selectedOption.dataset.price;
                    updateRow();
                }
            }

            productSelect.addEventListener('change', onProductSelect);
            priceInput.addEventListener('input', updateRow);
            quantityInput.addEventListener('input', updateRow);
            
            if (customerTypeSelect) {
                customerTypeSelect.addEventListener('change', onCustomerTypeSelect);
            }

            removeBtn.addEventListener('click', () => {
                row.remove();
                updateGrandTotal();
                toggleRemoveButtons();
            });
        }

        // Function to update the grand total
        function updateGrandTotal() {
            let total = 0;
            document.querySelectorAll('.product-row').forEach(row => {
                const subtotalText = row.querySelector('.subtotal-text').textContent;
                total += parseFloat(subtotalText.replace(/[^0-9.-]+/g, "")) || 0;
            });
            grandTotalEl.textContent = `₦${total.toLocaleString('en-NG', { minimumFractionDigits: 2 })}`;
        }

        // Function to show/hide remove buttons
        function toggleRemoveButtons() {
            const rows = document.querySelectorAll('.product-row');
            rows.forEach((row, index) => {
                const removeBtn = row.querySelector('.remove-product-btn');
                removeBtn.style.display = rows.length > 1 ? 'inline-block' : 'none';
            });
        }

        // Add new product row
        document.getElementById('add-product-btn').addEventListener('click', () => {
            const firstRow = container.querySelector('.product-row');
            const newRow = firstRow.cloneNode(true);
            const newRowId = rowCounter++;
            
            newRow.dataset.rowId = newRowId;
            newRow.querySelectorAll('select, input').forEach(input => {
                input.name = input.name.replace(/products\[\d+\]/, `products[${newRowId}]`);
                input.value = '';
            });
            newRow.querySelector('.subtotal-text').textContent = '₦0.00';
            
            container.appendChild(newRow);
            initializeRow(newRow);
            toggleRemoveButtons();
        });

        // Initialize the first row
        initializeRow(container.querySelector('.product-row'));
        toggleRemoveButtons();

        // Creditor section logic
        const paymentTypeSelect = document.getElementById('payment_type');
        const creditorSection = document.getElementById('creditor-section');
        const amountPaidSection = document.getElementById('amount-paid-section');

        function toggleCreditorSection() {
            const isCredit = paymentTypeSelect.value === 'credit';
            creditorSection.style.display = isCredit ? 'block' : 'none';
            amountPaidSection.style.display = isCredit ? 'block' : 'none';
            creditorSection.querySelector('select').required = isCredit;
        }

        paymentTypeSelect.addEventListener('change', toggleCreditorSection);
        toggleCreditorSection(); // Initial check

        // Autofill customer name/phone when selecting existing creditor
        const creditorSelect = document.getElementById('creditor_id');
        const mainNameInput = document.getElementById('customer_name');
        const mainPhoneInput = document.getElementById('customer_phone');

        creditorSelect.addEventListener('change', () => {
            const opt = creditorSelect.options[creditorSelect.selectedIndex];
            if (!opt || !opt.value) return;
            if (opt.dataset.name && !mainNameInput.value.trim()) {
                mainNameInput.value = opt.dataset.name;
            }
            if (opt.dataset.phone && !mainPhoneInput.value.trim()) {
                mainPhoneInput.value = opt.dataset.phone;
            }
        });

        // In-page Create New Customer Modal
        const modal = document.getElementById('new-customer-modal');
        const modalForm = document.getElementById('new-customer-form');
        const modalError = document.getElementById('new-customer-error');
        const modalName = document.getElementById('modal_customer_name');
        const modalPhone = document.getElementById('modal_customer_phone');
        const modalEmail = document.getElementById('modal_customer_email');
        const modalAddress = document.getElementById('modal_customer_address');
        const saveCustomerBtn = document.getElementById('save-new-customer-btn');

        function openCustomerModal() {
            modalError.classList.add('hidden');
            modalError.textContent = '';
            if (!modalName.value.trim() && mainNameInput.value.trim()) {
                modalName.value = mainNameInput.value.trim();
            }
            if (!modalPhone.value.trim() && mainPhoneInput.value.trim()) {
                modalPhone.value = mainPhoneInput.value.trim();
            }
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            modalName.focus();
        }

        function closeCustomerModal() {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        document.querySelectorAll('.open-new-customer-modal').forEach(btn => {
            btn.addEventListener('click', openCustomerModal);
        });
        document.getElementById('close-new-customer-modal').addEventListener('click', closeCustomerModal);
        document.getElementById('cancel-new-customer-modal').addEventListener('click', closeCustomerModal);
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeCustomerModal();
        });

        modalForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            modalError.classList.add('hidden');
            modalError.textContent = '';
            saveCustomerBtn.disabled = true;
            saveCustomerBtn.textContent = 'Saving...';

            try {
                const res = await fetch('{{ route('admin.creditors.store') }}', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    body: JSON.stringify({
                        name: modalName.value.trim(),
                        phone: modalPhone.value.trim() || null,
                        email: modalEmail.value.trim() || null,
                        address: modalAddress.value.trim() || null,
                    }),
                });
                const payload = await res.json();
                if (!res.ok) {
                    const firstFieldError = payload.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstFieldError || payload.message || 'Unable to create customer.');
                }

                const c = payload.creditor;
                const option = document.createElement('option');
                option.value = String(c.id);
                option.textContent = c.name;
                option.dataset.name = c.name || '';
                option.dataset.phone = c.phone || '';
                creditorSelect.appendChild(option);
                creditorSelect.value = String(c.id);

                if (c.name) mainNameInput.value = c.name;
                if (c.phone) mainPhoneInput.value = c.phone;

                modalForm.reset();
                closeCustomerModal();
            } catch (err) {
                modalError.textContent = err.message || 'Unable to create customer.';
                modalError.classList.remove('hidden');
            } finally {
                saveCustomerBtn.disabled = false;
                saveCustomerBtn.textContent = 'Save Customer';
            }
        });
    });
    </script>
</x-shop-layout>
