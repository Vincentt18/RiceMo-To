// Sample orders for the development preview (?preview=cards, only when the server allows it).

const sampleItem = (name, quantity, unitPrice, options = '[]') => ({
  menu_item_id: 1,
  item_name: name,
  quantity,
  unit_price: unitPrice,
  image_url: '/assets/images/rice-moto-seal.png',
  options_json: options,
});

export const previewOrders = () => {
  const createdAt = new Date().toISOString();
  const history = (...statuses) => statuses.map((status) => ({ status, created_at: createdAt }));
  return [
    {
      id: 900001,
      order_number: 'PREVIEW-ACTIVE-001',
      status: 'preparing',
      order_type: 'delivery',
      payment_method: 'cod',
      total: 345,
      created_at: createdAt,
      history: history('pending', 'preparing'),
      items: [sampleItem('Sample Tapsilog', 2, 172.5, JSON.stringify([{ addon_id: 1, name: 'Fried egg' }]))],
    },
    {
      id: 900002,
      order_number: 'PREVIEW-PAST-002',
      status: 'completed',
      order_type: 'takeout',
      payment_method: 'cod',
      total: 185,
      created_at: createdAt,
      history: history('pending', 'completed'),
      items: [sampleItem('Sample Chicken Inasal Bowl', 1, 185)],
    },
    {
      id: 900003,
      order_number: 'PREVIEW-CANCELLED-003',
      status: 'cancelled',
      order_type: 'dine_in',
      payment_method: 'cod',
      total: 145,
      created_at: createdAt,
      history: history('pending', 'cancelled'),
      items: [sampleItem('Sample Crispy Porksilog', 1, 145)],
    },
  ];
};
