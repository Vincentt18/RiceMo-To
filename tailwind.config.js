module.exports = {
  content: [
    './public/**/*.php',
    './public/assets/js/**/*.js',
    './src/**/*.php'
  ],
  theme: {
    extend: {
      colors: {
        ink: '#18181B',
        paper: '#FAFAF9',
        saffron: '#F59E0B',
        herb: '#16A34A',
        chili: '#DC2626'
      },
      fontFamily: {
        sans: ['Inter', 'sans-serif'],
        display: ['Plus Jakarta Sans', 'sans-serif']
      }
    }
  },
  plugins: []
};
